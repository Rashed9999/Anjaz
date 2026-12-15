<?php

namespace Tests\Feature;

use App\Services\Messaging\SmsOperationsJournal;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class SmsOperationsJournalTest extends TestCase
{
    use DatabaseTruncation;

    /** AMIAL-OWNER-CONTROL-360 — إعداداتُ المنصّة وحوكمتُها لا تُفرَّغ بين الاختبارات. */
    protected array $exceptTables = ['migrations', 'operational_settings', 'feature_flags', 'runtime_settings'];

    // Journal writes require autocommit. Preserve the migration-seeded platform tables.
    protected array $tablesToTruncate = ['sms_operations_events'];

    public function test_journal_is_opt_in_and_contains_no_raw_reference_or_message(): void
    {
        $journal = app(SmsOperationsJournal::class);
        config(['messaging.private_sms.journal_enabled' => false]);
        $this->assertNull($journal->start('otp-ar-v1'));
        config(['messaging.private_sms.journal_enabled' => true]);
        $id = $journal->start('otp-ar-v1');
        $journal->finish($id, ['state' => 'unknown', 'message_id' => 'test-private-reference'], 123);
        $this->assertDatabaseHas('sms_operations_events', ['attempt_id' => $id, 'event' => 'started']);
        $this->assertDatabaseHas('sms_operations_events', ['attempt_id' => $id, 'event' => 'unknown',
            'provider_reference_hash' => hash('sha256', 'test-private-reference')]);
        $this->assertStringNotContainsString('test-private-reference', json_encode(DB::table('sms_operations_events')->get()));
        $this->assertSame(1, $journal->summary()['unknown']);
    }

    protected function setUp(): void
    {
        parent::setUp();
    }
}
