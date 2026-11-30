<?php

namespace Tests\Feature;

use App\Payments\Models\Payment;
use App\Payments\Services\PaymentService;
use App\Users\Jobs\GeneratePersonalDataExport;
use App\Users\Models\AuditLog;
use App\Users\Models\ConsentRecord;
use App\Users\Models\GdprExport;
use App\Users\Models\GdprRequest;
use App\Users\Models\User;
use App\Users\Services\GdprErasureService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class GdprWorkflowTest extends TestCase
{
    use RefreshDatabase;

    public function test_export_is_tenant_safe_and_excludes_provider_payloads(): void
    {
        Storage::fake('local');
        $subject = User::factory()->create();
        $otherTenantUser = User::factory()->create();
        $request = GdprRequest::query()->create([
            'organization_id' => $subject->organization_id, 'user_id' => $subject->id,
            'type' => 'export', 'status' => 'processing', 'requested_by' => $subject->id,
        ]);
        $export = GdprExport::query()->create([
            'organization_id' => $subject->organization_id, 'user_id' => $subject->id,
            'gdpr_request_id' => $request->id, 'status' => 'pending', 'disk' => 'local',
        ]);

        (new GeneratePersonalDataExport($export->id))->handle();
        $payload = Storage::disk('local')->get($export->fresh()->path);

        $this->assertStringContainsString($subject->email, $payload);
        $this->assertStringNotContainsString($otherTenantUser->email, $payload);
        $this->assertStringNotContainsString('provider_payload', $payload);
    }

    public function test_consent_withdrawal_is_an_append_only_event_and_becomes_effective(): void
    {
        $user = User::factory()->create();
        foreach ([true, false] as $granted) {
            ConsentRecord::query()->create([
                'organization_id' => $user->organization_id, 'user_id' => $user->id, 'purpose' => 'notifications',
                'channel' => 'mail', 'policy_version' => '2026-01', 'granted' => $granted,
                'occurred_at' => now()->addSecond($granted ? 0 : 1), 'source' => 'self_service', 'actor_id' => $user->id,
            ]);
        }

        $this->assertCount(2, $user->consentRecords);
        $this->assertFalse($user->consentsTo('mail'));
        $this->assertFalse($user->consentRecords()->first()->delete());
    }

    public function test_erasure_deletes_user_and_keeps_financial_record_snapshot(): void
    {
        $actor = User::factory()->create();
        $subject = User::factory()->create(['organization_id' => $actor->organization_id, 'first_name' => 'Ion', 'last_name' => 'Admin']);
        $payment = Payment::query()->create([
            'organization_id' => $subject->organization_id, 'first_name' => 'Ana', 'last_name' => 'Popescu',
            'payment_type_id' => Payment::TYPE_CASH, 'status' => Payment::STATUS_CONFIRMED, 'amount' => 50,
            'paid_at' => now(), 'admin_id' => $subject->id, 'provider_payload' => ['secret' => 'provider-secret'],
        ]);
        $log = AuditLog::query()->create([
            'organization_id' => $subject->organization_id, 'model_type' => User::class, 'model_id' => $subject->id,
            'subject_user_id' => $subject->id, 'changed_by' => $subject->id, 'event_type' => 'user.updated',
            'action' => 'updated', 'old_values' => ['email' => $subject->email], 'new_values' => ['email' => 'new@example.com'],
        ]);
        $request = GdprRequest::query()->create([
            'organization_id' => $subject->organization_id, 'user_id' => $subject->id,
            'type' => 'erasure', 'status' => 'pending', 'requested_by' => $subject->id,
        ]);

        app(GdprErasureService::class)->execute($request, $subject, $actor);

        $this->assertDatabaseMissing('users', ['id' => $subject->id]);
        $this->assertDatabaseHas('payments', [
            'id' => $payment->id, 'first_name' => 'Ana', 'amount' => 50, 'admin_id' => null, 'admin_name' => 'Ion Admin',
        ]);
        $this->assertNull($log->fresh()->subject_user_id);
        $this->assertNull($log->fresh()->old_values);
        $this->assertDatabaseMissing('audit_logs', ['action' => 'deleted', 'model_type' => User::class]);
        $this->assertNull($request->fresh()->user_id);
        $this->assertSame('completed', $request->fresh()->status);
        $this->assertNotEmpty($request->fresh()->execution_proof);
    }

    public function test_deleting_client_keeps_payment_history_with_client_identity(): void
    {
        $operator = User::factory()->create();
        $client = User::factory()->create(['organization_id' => $operator->organization_id, 'first_name' => 'Maria', 'last_name' => 'Ionescu', 'email' => 'maria@example.com']);
        $serviceId = DB::table('services')->insertGetId([
            'organization_id' => $operator->organization_id, 'name' => 'Abonament lunar', 'description' => 'Test',
            'price' => 100, 'currency' => 'RON', 'duration_days' => 30, 'is_active' => true,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $assignmentId = DB::table('service_user')->insertGetId([
            'service_id' => $serviceId, 'user_id' => $client->id, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $payment = app(PaymentService::class)->create([
            'first_name' => 'Maria', 'last_name' => 'Ionescu', 'payment_type_id' => Payment::TYPE_CASH,
            'model_type' => Payment::MODEL_TYPE_SERVICE_USER, 'model_id' => $assignmentId, 'amount' => 100, 'paid_at' => now(),
        ], $operator);
        DB::table('service_user')->where('id', $assignmentId)->update(['invoice_number' => 'F-0001']);
        $request = GdprRequest::query()->create([
            'organization_id' => $client->organization_id, 'user_id' => $client->id,
            'type' => 'erasure', 'status' => 'pending', 'requested_by' => $operator->id,
        ]);

        app(GdprErasureService::class)->execute($request, $client, $operator);

        $this->assertDatabaseMissing('users', ['id' => $client->id]);
        $this->assertDatabaseMissing('service_user', ['id' => $assignmentId]);
        $payment->refresh();
        $this->assertNull($payment->client_user_id);
        $this->assertSame('Maria', $payment->client_first_name);
        $this->assertSame('Ionescu', $payment->client_last_name);
        $this->assertSame('maria@example.com', $payment->client_email);
        $this->assertSame('F-0001', $payment->invoice_number);
        $this->assertStringContainsString('Abonament lunar', $payment->payable_description);
        $this->assertSame(Payment::STATUS_CONFIRMED, $payment->status);
        $this->assertNotNull($payment->receipt_number);
    }
}
