<?php

namespace App\Http\Controllers\Web;

use App\Models\User;
use App\Services\Support\SupportTicketService;
use App\Support\Phone;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class AccountDeletionRequestController
{
    public function __invoke(Request $request, SupportTicketService $tickets): RedirectResponse
    {
        $input = $request->validate(['phone' => ['required', 'string', 'regex:/^\+?[0-9]{7,15}$/']]);
        $customer = User::customer()->whereIn('phone', Phone::variants($input['phone']))->first();
        if ($customer) {
            $tickets->requestAccountDeletion($customer);
        }

        return redirect()->route('site.delete-account')->with('deletion_submitted', true);
    }
}
