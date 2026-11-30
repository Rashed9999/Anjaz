<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('messaging_outbox', function (Blueprint $table): void {
            $table->text('recipient_ciphertext')->nullable();
            $table->longText('payload_ciphertext')->nullable();
            $table->char('dedupe_key', 64)->nullable()->unique();
            $table->char('dedupe_fingerprint', 64)->nullable();
            $table->char('claim_token', 36)->nullable();
        });

        // Preserve existing contents encrypted; never replay an unknown send.
        DB::table('messaging_outbox')
            ->where(function ($q): void {
                $q->whereNotNull('recipient')->orWhereNotNull('payload');
            })->chunkById(100, function ($rows): void {
                foreach ($rows as $row) {
                    DB::table('messaging_outbox')->where('id', $row->id)->update([
                        'recipient_ciphertext' => $row->recipient === null ? null : Crypt::encryptString((string) $row->recipient),
                        'payload_ciphertext' => Crypt::encryptString((string) ($row->payload ?? '{}')),
                        'recipient' => null,
                        'payload' => null,
                        'status' => in_array($row->status, ['pending', 'dispatched', 'failed'], true) ? 'uncertain' : $row->status,
                        'updated_at' => now(),
                    ]);
                }
            });
        DB::table('messaging_outbox')->whereIn('status', ['pending', 'dispatched', 'failed'])
            ->update(['status' => 'uncertain', 'last_error' => 'LEGACY_RECONCILIATION_REQUIRED', 'updated_at' => now()]);
    }

    public function down(): void
    {
        if (DB::table('messaging_outbox')->exists()) {
            throw new RuntimeException('OUTBOX_ROLLBACK_REQUIRES_DRAIN_AND_BACKUP');
        }
        Schema::table('messaging_outbox', function (Blueprint $table): void {
            $table->dropUnique(['dedupe_key']);
            $table->dropColumn(['recipient_ciphertext', 'payload_ciphertext', 'dedupe_key', 'dedupe_fingerprint', 'claim_token']);
        });
    }
};
