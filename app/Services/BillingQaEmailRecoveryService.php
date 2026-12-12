<?php

namespace App\Services;

use App\Models\BillingQaEmailDispatch;
use App\Models\BillingQaEmailEvent;
use Illuminate\Support\Facades\DB;

class BillingQaEmailRecoveryService
{
    public function recoverStaleProcessing(int $limit = 100): int
    {
        return DB::transaction(function () use ($limit): int {
            $stale = BillingQaEmailDispatch::query()
                ->where('status', 'processing')
                ->whereNotNull('started_at')
                ->where('started_at', '<=', now()->subMinutes(3))
                ->orderBy('id')
                ->limit($limit)
                ->lockForUpdate()
                ->get();
            $recovered = 0;

            foreach ($stale as $dispatch) {
                $message = 'El worker no confirmó el resultado a tiempo. Estado incierto; no habrá reintento automático.';
                $updated = BillingQaEmailDispatch::query()
                    ->whereKey($dispatch->id)
                    ->where('status', 'processing')
                    ->update(['status' => 'uncertain', 'uncertain_at' => now(), 'safe_error' => $message, 'updated_at' => now()]);
                if ($updated !== 1) {
                    continue;
                }

                BillingQaEmailEvent::query()->create([
                    'billing_qa_email_dispatch_id' => $dispatch->id,
                    'attempt_number' => 1,
                    'status' => 'uncertain',
                    'safe_message' => $message,
                    'created_at' => now(),
                ]);
                $recovered++;
            }

            return $recovered;
        });
    }
}
