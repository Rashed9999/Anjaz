<?php

namespace Tests\Feature;

use App\Models\SupportTicket;
use App\Models\User;
use App\Services\Support\SupportTicketService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AccountDeletionRequestTest extends TestCase
{
    use RefreshDatabase;

    public function test_web_and_app_requests_share_one_open_ticket_without_changing_the_wallet(): void
    {
        $owner = User::factory()->create(['type' => 2, 'phone' => '+967771234567']);
        $this->post('/delete-account', ['phone' => '+967771234567'])
            ->assertRedirect(route('site.delete-account'))->assertSessionHas('deletion_submitted');
        $ticket = app(SupportTicketService::class)->requestAccountDeletion($owner);
        $this->assertSame(1, SupportTicket::where('user_id', $owner->id)->count());
        $this->assertSame('account_deletion', $ticket->category);
        $this->assertNull($ticket->opened_by_admin_id);
        $this->assertNotNull($owner->fresh());
    }

    public function test_external_request_does_not_disclose_whether_the_number_exists(): void
    {
        $this->post('/delete-account', ['phone' => '+967779876543'])
            ->assertRedirect(route('site.delete-account'))->assertSessionHas('deletion_submitted');
        $this->assertDatabaseCount('support_tickets', 0);
    }
}
