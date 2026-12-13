<?php

namespace App\Services;

use App\Models\ElectronicDocument;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\CarbonImmutable;

class ElectronicDocumentPdfRenderer
{
    public function renderTestingInvoice(ElectronicDocument $document): string
    {
        $allowedStatus = $document->document_type === 'boleta'
            ? in_array($document->status, ['ready_for_summary', 'locally_generated', 'summary_pending', 'summary_uncertain', 'summary_failed', 'reported', 'summary_rejected'], true) && filled($document->xml_path)
            : (in_array($document->status, ['accepted', 'accepted_observed', 'rejected'], true)
                || ($document->status === 'locally_generated' && filled($document->xml_path)));
        abort_unless(in_array($document->document_type, ['factura', 'boleta'], true)
            && $allowedStatus
            && $document->environment === 'testing'
            && filled($document->series) && filled($document->document_number), 404);

        $document->loadMissing('receiptSummaryItem.summary');
        $timezone = (string) config('app.timezone', 'UTC');
        $renderedAt = CarbonImmutable::now($timezone);

        return Pdf::loadView('electronic-invoices.testing-invoice', [
            'document' => $document,
            'seller' => $document->seller_snapshot ?? [],
            'recipient' => $document->recipient_snapshot ?? [],
            'items' => data_get($document->lines_snapshot, 'items', []),
            'tax' => data_get($document->amounts_snapshot, 'tax_snapshot', []),
            'amounts' => $document->amounts_snapshot ?? [],
            'statusLabel' => $this->documentStatusLabel($document),
            'communicationLabel' => $this->communicationLabel($document),
            'renderedAtLabel' => $this->dateLabel($renderedAt, $timezone),
            'documentIssuedAtLabel' => $document->confirmed_at
                ? $this->dateLabel(CarbonImmutable::instance($document->confirmed_at)->setTimezone($timezone), $timezone)
                : 'No disponible',
        ])->setPaper('a4')->setOption([
            'isRemoteEnabled' => false,
            'isPhpEnabled' => false,
            'isJavascriptEnabled' => false,
            'isHtml5ParserEnabled' => true,
        ])->output();
    }

    private function documentStatusLabel(ElectronicDocument $document): string
    {
        return match ($document->status) {
            'locally_generated' => 'Generado y validado localmente; no transmitido ni aceptado por SUNAT',
            'ready_for_summary' => 'Firmado localmente; pendiente de inclusión en un resumen',
            'summary_pending' => 'Incluido en un resumen; procesamiento pendiente',
            'summary_uncertain' => 'Incluido en un resumen; resultado incierto',
            'summary_failed' => 'Falló el procesamiento del resumen',
            'summary_rejected' => 'El resumen asociado fue rechazado; revise el resultado de comunicación',
            'reported' => $document->receiptSummaryItem
                ? 'Incluido en un resumen; resultado de comunicación indicado por separado'
                : 'Reportado; resultado de comunicación no disponible',
            'accepted' => 'Aceptado en ambiente de pruebas',
            'accepted_observed' => 'Aceptado con observaciones en ambiente de pruebas',
            'rejected' => 'Rechazado en ambiente de pruebas',
            default => 'Estado documental no disponible',
        };
    }

    private function communicationLabel(ElectronicDocument $document): string
    {
        $item = $document->receiptSummaryItem;
        $summary = $item?->summary;
        if (! $item || ! $summary) {
            return $document->document_type === 'boleta'
                ? 'Sin resultado de resumen asociado'
                : 'No aplica resumen diario a este documento';
        }
        $mode = data_get($summary->snapshot, 'communication_mode');
        $summaryStatus = (string) $summary->status;
        $communicationStatus = (string) $summary->communication_status;
        $itemStatus = (string) $item->result_status;

        if ($mode === 'local_simulation') {
            if ($document->status === 'reported' && $summary->local_simulation_id && ! $summary->external_ticket
                && $summaryStatus === 'simulated_accepted' && $communicationStatus === 'accepted'
                && $itemStatus === 'simulated_accepted') {
                return 'Aceptación simulada LOCAL-SIM; no es aceptación SUNAT';
            }
            if ($document->status === 'reported' && $summary->local_simulation_id && ! $summary->external_ticket
                && $summaryStatus === 'simulated_accepted_observed' && $communicationStatus === 'accepted_observed'
                && $itemStatus === 'simulated_accepted_observed') {
                return 'Aceptación simulada LOCAL-SIM con observaciones; no es aceptación SUNAT';
            }

            return match (true) {
                $document->status === 'summary_pending'
                    && $summaryStatus === 'simulated_processing_pending' && $communicationStatus === 'ticket_pending'
                    && $summary->local_simulation_id !== null && in_array($itemStatus, ['simulated_ticket', 'simulated_pending'], true) => 'Procesamiento simulado pendiente (LOCAL-SIM)',
                $document->status === 'summary_rejected'
                    && $summaryStatus === 'simulated_rejected' && $communicationStatus === 'rejected'
                    && $itemStatus === 'simulated_rejected' && ! $summary->external_ticket => 'Resultado rechazado en LOCAL-SIM; no es un rechazo de SUNAT',
                in_array($document->status, ['summary_uncertain', 'summary_failed'], true)
                    && in_array($communicationStatus, ['uncertain', 'soap_fault', 'http_error'], true)
                    && str_starts_with($summaryStatus, 'simulated_') && str_starts_with($itemStatus, 'simulated_')
                    && ! $summary->external_ticket => 'Resultado incierto o fallido en LOCAL-SIM; requiere revisión',
                default => 'Resultado de comunicación no disponible',
            };
        }

        if ($mode === 'sunat_beta') {
            $hasExternalTicket = filled($summary->external_ticket)
                && ! str_starts_with((string) $summary->external_ticket, 'LOCAL-SIM-');
            if ($document->status === 'reported' && $hasExternalTicket && filled($document->cdr_path)
                && $summaryStatus === 'beta_accepted' && $communicationStatus === 'accepted'
                && $itemStatus === 'beta_accepted') {
                return 'Aceptación SUNAT Beta validada mediante CDR; no es autorización de producción';
            }
            if ($document->status === 'reported' && $hasExternalTicket && filled($document->cdr_path)
                && $summaryStatus === 'beta_accepted_observed' && $communicationStatus === 'accepted_observed'
                && $itemStatus === 'beta_accepted_observed') {
                return 'Aceptación SUNAT Beta con observaciones, validada mediante CDR; no es autorización de producción';
            }

            return match (true) {
                $document->status === 'summary_pending' && $hasExternalTicket && $communicationStatus === 'ticket_pending'
                    && $summaryStatus === 'beta_processing_pending' && $itemStatus === 'beta_ticket_pending' => 'Ticket SUNAT Beta; procesamiento pendiente',
                in_array($document->status, ['summary_uncertain', 'summary_failed'], true)
                    && in_array($communicationStatus, ['uncertain', 'soap_fault', 'http_error'], true)
                    && str_starts_with($summaryStatus, 'beta_') && str_starts_with($itemStatus, 'beta_') => 'Resultado de comunicación Beta incierto o fallido; requiere revisión',
                $document->status === 'summary_rejected' && $hasExternalTicket && filled($document->cdr_path)
                    && $communicationStatus === 'rejected'
                    && $summaryStatus === 'beta_rejected' && $itemStatus === 'beta_rejected' => 'Resumen rechazado por SUNAT Beta; no es resultado de producción',
                default => 'Resultado de comunicación no disponible',
            };
        }

        return 'Resultado de comunicación no disponible';
    }

    private function dateLabel(CarbonImmutable $date, string $timezone): string
    {
        return $date->setTimezone($timezone)->format('Y-m-d H:i:s P').' ('.$timezone.')';
    }
}
