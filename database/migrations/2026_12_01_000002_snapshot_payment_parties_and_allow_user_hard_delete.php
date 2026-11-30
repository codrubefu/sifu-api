<?php

use App\Payments\Services\PaymentSnapshotService;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Payments keep their own copy of who paid, for what and who recorded it, so a
 * user can be hard-deleted (GDPR erasure) without losing financial history.
 * Foreign keys that blocked or cascaded a user delete into business records are
 * relaxed to SET NULL.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payments', function (Blueprint $table): void {
            $table->foreignId('client_user_id')->nullable()->after('last_name')->constrained('users')->nullOnDelete();
            $table->string('client_first_name')->nullable()->after('client_user_id');
            $table->string('client_last_name')->nullable()->after('client_first_name');
            $table->string('client_email')->nullable()->after('client_last_name');
            $table->string('payable_description', 500)->nullable()->after('model_id');
            $table->string('invoice_number')->nullable()->after('receipt_number');
            $table->string('bill_number')->nullable()->after('invoice_number');
            $table->string('admin_name')->nullable()->after('admin_id');
        });

        $this->relaxUserForeignKey('payments', 'admin_id');
        $this->relaxUserForeignKey('articles', 'created_by');
        $this->relaxUserForeignKey('segments', 'created_by');
        $this->relaxUserForeignKey('report_exports', 'requested_by');
        $this->relaxUserForeignKey('campaigns', 'created_by');

        $snapshots = app(PaymentSnapshotService::class);
        DB::table('payments')->orderBy('id')->chunkById(500, function ($payments) use ($snapshots): void {
            foreach ($payments as $payment) {
                $attributes = $snapshots->attributesFor((string) $payment->model_type, $payment->model_id ? (int) $payment->model_id : null);
                $attributes['admin_name'] = $snapshots->userName($payment->admin_id ? (int) $payment->admin_id : null);

                $attributes = array_filter($attributes, fn ($value): bool => $value !== null);
                if ($attributes !== []) {
                    DB::table('payments')->where('id', $payment->id)->update($attributes);
                }
            }
        });
    }

    public function down(): void
    {
        // Restoring NOT NULL / restrict only works while no user has been hard-deleted.
        $this->restoreUserForeignKey('campaigns', 'created_by', 'restrict');
        $this->restoreUserForeignKey('report_exports', 'requested_by', 'restrict');
        $this->restoreUserForeignKey('segments', 'created_by', 'restrict');
        $this->restoreUserForeignKey('articles', 'created_by', 'cascade');
        $this->restoreUserForeignKey('payments', 'admin_id', null);

        Schema::table('payments', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('client_user_id');
            $table->dropColumn([
                'client_first_name', 'client_last_name', 'client_email', 'payable_description',
                'invoice_number', 'bill_number', 'admin_name',
            ]);
        });
    }

    private function relaxUserForeignKey(string $table, string $column): void
    {
        Schema::table($table, function (Blueprint $blueprint) use ($column): void {
            $blueprint->dropForeign([$column]);
        });

        Schema::table($table, function (Blueprint $blueprint) use ($column): void {
            $blueprint->unsignedBigInteger($column)->nullable()->change();
            $blueprint->foreign($column)->references('id')->on('users')->nullOnDelete();
        });
    }

    private function restoreUserForeignKey(string $table, string $column, ?string $onDelete): void
    {
        Schema::table($table, function (Blueprint $blueprint) use ($column): void {
            $blueprint->dropForeign([$column]);
        });

        Schema::table($table, function (Blueprint $blueprint) use ($column, $onDelete): void {
            $blueprint->unsignedBigInteger($column)->nullable(false)->change();
            $foreign = $blueprint->foreign($column)->references('id')->on('users');
            if ($onDelete !== null) {
                $foreign->onDelete($onDelete);
            }
        });
    }
};
