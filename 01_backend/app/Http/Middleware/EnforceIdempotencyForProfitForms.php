<?php

namespace App\Http\Middleware;

use App\Exceptions\DuplicateTransactionException;
use App\Services\IdempotencyService;
use Closure;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

class EnforceIdempotencyForProfitForms
{
    public function __construct(private readonly IdempotencyService $keys) {}

    public function handle(Request $request, Closure $next): Response
    {
        $key = $request->input('idempotency_key');
        abort_unless(is_string($key) && preg_match('/^[a-zA-Z0-9_-]{16,128}$/D', $key), 422);
        $actor = $request->user('user');
        abort_unless($actor, 403);
        $endpoint = 'POST '.$request->path();
        $notice = $request->routeIs('*.distribution.decide', '*.profits.decide') ? 'profit_decision' : 'profit_approval';
        $destination = $request->routeIs('*.profits.*') ? 'admin.amial.fees.profits.index' : 'admin.amial.fees.profit';

        try {
            return DB::transaction(function () use ($key, $actor, $endpoint, $notice, $destination, $request, $next) {
                $claim = $this->keys->begin($key, $actor->id, $endpoint, $request->except('_token'));
                if ($claim['status'] === 'replay') {
                    return redirect()->route($destination)->with($notice, $claim['response']['notice']);
                }
                abort_unless($claim['status'] === 'new', 409);

                $response = $next($request);
                if ($response instanceof RedirectResponse && in_array('errors', $request->session()->get('_flash.new', []), true)
                    && $request->session()->get('errors')->has('distribution')) {
                    $this->keys->fail($key, $actor->id, $endpoint, 422, []);
                    return $response;
                }

                $message = $request->session()->get($notice);
                abort_unless($response instanceof RedirectResponse && is_string($message), 500);
                $this->keys->complete($key, $actor->id, $endpoint, 302, ['notice' => $message]);
                return $response;
            });
        } catch (DuplicateTransactionException) {
            abort(409);
        }
    }
}
