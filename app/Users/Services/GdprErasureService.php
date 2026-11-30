<?php

namespace App\Users\Services;

use App\Payments\Services\PaymentSnapshotService;
use App\Users\Models\GdprRequest;
use App\Users\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

class GdprErasureService
{
    public function __construct(private readonly PaymentSnapshotService $paymentSnapshots) {}

    /**
     * Hard-deletes the user. Payments keep their own snapshot (payer, client,
     * payable, invoice numbers, recording admin), so financial history survives;
     * everything else that references the user cascades or is set to null.
     */
    public function execute(GdprRequest $request, User $subject, User $actor): void
    {
        DB::transaction(function () use ($request, $subject, $actor): void {
            $fingerprint = hash('sha256', $subject->organization_id.'|'.$subject->id.'|'.config('app.key'));

            // Freeze the financial history before the service/event pivots cascade away.
            $this->paymentSnapshots->refreshForUser($subject);
            DB::table('payments')->where('client_user_id', $subject->id)->update(['provider_payload' => null]);

            // Polymorphic rows have no foreign key, so they would not cascade.
            DB::table('custom_field_values')->where('entity_type', User::class)->where('entity_id', $subject->id)->delete();

            // Keep the row (it still counts in the hourly e-mail window) but drop personal data.
            DB::table('email_logs')->where('user_id', $subject->id)->update(['user_id' => null, 'recipients' => null, 'subject' => null, 'updated_at' => now()]);

            // Stored files are not removed by the row cascade.
            DB::table('user_documents')->where('user_id', $subject->id)->get(['disk', 'path'])
                ->each(fn ($document) => Storage::disk($document->disk)->delete($document->path));

            // Operational activity is retained only as anonymous statistics.
            DB::table('audit_logs')
                ->where(function ($query) use ($subject): void {
                    $query->where('subject_user_id', $subject->id)
                        ->orWhere(fn ($query) => $query->where('model_type', User::class)->where('model_id', $subject->id));
                })
                ->update(['subject_user_id' => null, 'model_id' => null, 'old_values' => null, 'new_values' => null]);

            $request->update([
                'status' => 'completed', 'processed_by' => $actor->id, 'processed_at' => now(),
                'user_id' => null, 'requested_by' => $request->requested_by === $subject->id ? null : $request->requested_by,
                'subject_fingerprint' => $fingerprint,
                'details' => null,
                'execution_proof' => [
                    'policy' => 'gdpr-retention-v2', 'executed_at' => now()->toIso8601String(),
                    'actions' => ['documents_deleted', 'activity_anonymized', 'financial_records_snapshotted', 'account_deleted'],
                ],
            ]);

            // Quietly: the model audit trail would otherwise store the deleted personal data again.
            $subject->deleteQuietly();
        });
    }
}
