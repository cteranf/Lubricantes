<?php

namespace App\Mail;

use App\Models\BillingQaEmailDispatch;
use Illuminate\Mail\Mailable;

class BillingQaSimulationMail extends Mailable
{
    public function __construct(public BillingQaEmailDispatch $dispatch, public array $business, private string $pdfBytes, private string $xmlBytes) {}

    public function build(): self
    {
        $document = $this->dispatch->document;
        $number = $document->series.'-'.str_pad((string) $document->document_number, 8, '0', STR_PAD_LEFT);

        return $this->from((string) config('mail.from.address'), (string) config('mail.from.name'))
            ->subject('SIMULACIÓN — SIN VALIDEZ TRIBUTARIA · '.$number)
            ->view('mail.billing-qa-simulation', ['business' => $this->business, 'document' => $document, 'number' => $number, 'dispatch' => $this->dispatch])
            ->attachData($this->pdfBytes, 'SIMULACION-'.$number.'-PRUEBA.pdf', ['mime' => 'application/pdf'])
            ->attachData($this->xmlBytes, 'SIMULACION-'.$number.'.xml', ['mime' => 'application/xml']);
    }
}
