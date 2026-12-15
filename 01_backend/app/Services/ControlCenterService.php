<?php

namespace App\Services;

use App\Exceptions\FeatureBalanceUnknownException;
use App\Exceptions\FeatureHasFundsException;
use App\Models\FeatureFlag;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;

/**
 * Real operations only. A control without a server-side feature guard is
 * READ-ONLY and must never pretend that a toggle has disabled a service.
 * The same feature flag + intake policy powers all connected launch services.
 */
final class ControlCenterService
{
    public function __construct(
        private readonly FeatureFlagService $features,
        private readonly AuditService $audit,
        private readonly ServiceControlRegistry $registry,
    ) {}

    /**
     * Returns only approved connected services that actually have at least one
     * live HTTP write route guarded by `feature:<key>`.
     *
     * @return list<string>
     */
    public function guardedFeatures(): array
    {
        $routeGuarded = [];
        $hasSafePayCreate = false;

        foreach (Route::getRoutes() as $route) {
            if (array_intersect($route->methods(), ['POST', 'PUT', 'PATCH', 'DELETE']) === []) {
                continue;
            }
            $middlewares = $route->gatherMiddleware();
            foreach ($middlewares as $middleware) {
                if (! is_string($middleware) || ! str_starts_with($middleware, 'feature:')) {
                    continue;
                }
                $key = trim(substr($middleware, strlen('feature:')));
                if ($key !== '') {
                    $routeGuarded[$key] = true;
                }
            }

            $name = (string) $route->getName();
            if (str_ends_with($name, 'amial.safe-pay.create')
                && in_array('POST', $route->methods(), true)
                && in_array('feature:safe_payment', $middlewares, true)) {
                $hasSafePayCreate = true;
            }
        }

        $approved = [];
        foreach (ServiceControlRegistry::CONNECTED_KEYS as $key) {
            if ($key === ServiceControlRegistry::SAFE_PAYMENT) {
                if ($hasSafePayCreate && isset($routeGuarded[$key])) {
                    $approved[] = $key;
                }
                continue;
            }
            if (isset($routeGuarded[$key])) {
                $approved[] = $key;
            }
        }

        return $approved;
    }

    public function needsApproval(FeatureFlag $flag): bool
    {
        return (bool) $flag->is_core
            || in_array((string) $flag->category, ['financial', 'merchant'], true);
    }

    public function isControlOwner(User $actor): bool
    {
        return $actor->isPlatformOwner() && $actor->hasPlatformPermission('platform.settings.update');
    }

    public function quickControls(): array
    {
        $keys = $this->guardedFeatures();
        $pending = DB::table('control_center_requests')->useWritePdo()
            ->whereIn('feature_key', $keys)->where('status', 'pending')
            ->where('expires_at', '>', now())->get(['id','feature_key','requested_by','desired_enabled','desired_mode','created_at','expires_at'])->keyBy('feature_key');

        return FeatureFlag::query()->useWritePdo()
            ->leftJoin('control_center_policies as policy', 'policy.feature_key', '=', 'feature_flags.key')
            ->whereIn('feature_flags.key', $keys)
            ->orderBy('feature_flags.name_ar')
            ->get(['feature_flags.*', 'policy.mode', 'policy.revision as intake_revision'])
            ->map(function (FeatureFlag $flag) use ($pending): array {
                $valid = in_array($flag->mode, ServiceControlRegistry::VALID_MODES, true);

                return [
                    'key' => $flag->key,
                    'name' => $flag->name_ar,
                    'revision' => (int) $flag->intake_revision,
                    'mode' => $valid
                        ? ($flag->enabled ? $flag->mode : ServiceControlRegistry::MODE_MAINTENANCE)
                        : null,
                    'pending' => $pending->get($flag->key)?->id,
                    'request' => $pending->get($flag->key),
                    'approval' => $this->needsApproval($flag),
                ];
            })->all();
    }

    public function overview(): array
    {
        $guarded = array_fill_keys($this->guardedFeatures(), true);
        $policies = [];

        if (Schema::hasTable('control_center_policies')) {
            foreach (DB::table('control_center_policies')->useWritePdo()->get() as $row) {
                $policies[(string) $row->feature_key] = $row;
            }
        }

        return array_map(function (array $f) use ($guarded, $policies): array {
            $key = (string) $f['key'];
            $connected = isset($guarded[$key]);
            $policy = $policies[$key] ?? null;
            $policyMode = $policy?->mode;

            $f['connected'] = $connected;
            $f['approval_required'] = (bool) $f['is_core']
                || in_array((string) $f['category'], ['financial', 'merchant'], true);
            $f['can_control'] = $connected;

            if ($connected || $this->registry->isConnectedKey($key)) {
                $f['mode'] = in_array($policyMode, ServiceControlRegistry::VALID_MODES, true)
                    ? ($f['enabled'] ? $policyMode : ServiceControlRegistry::MODE_MAINTENANCE)
                    : 'UNAVAILABLE';
                $f['policy_revision'] = $policy !== null ? (int) $policy->revision : null;
                $f['enabled'] = (bool) $f['enabled'] && $policyMode === ServiceControlRegistry::MODE_RUNNING;
                // PAUSE_NEW / MAINTENANCE stops new intake without stranding held funds.
                $f['can_pause_new'] = $connected && $f['enabled'];
            }

            return $f;
        }, $this->features->overview());
    }

    /**
     * @return array{state:string,request_id:?int}
     */
    public function request(User $actor, string $key, bool $enable, string $reason, ?string $explicitMode = null, ?int $expectedRevision = null, ?string $ownerCode = null): array
    {
        if (mb_strlen(trim($reason)) < 20 || mb_strlen($reason) > 1000) {
            throw new \DomainException('REASON_REQUIRED');
        }

        $desiredMode = $explicitMode !== null
            ? ServiceControlRegistry::normalizeMode($explicitMode)
            : ($enable ? ServiceControlRegistry::MODE_RUNNING : ServiceControlRegistry::MODE_PAUSE_NEW);
        $desiredIntakeEnabled = $desiredMode === ServiceControlRegistry::MODE_RUNNING;

        $ownerProof = null;
        $actionKey = 'service.'.strtolower($desiredMode).'.'.$key;
        if ($this->isControlOwner($actor) && app(OwnerGovernanceService::class)->allowsDirect() && $ownerCode === null) {
            throw new \DomainException('OWNER_CODE_INVALID');
        }
        if ($ownerCode !== null) {
            $owner = $actor->fresh();
            if (! $owner || ! $this->isControlOwner($owner) || ! $this->registry->isConnectedKey($key)) {
                throw new AuthorizationException('FORBIDDEN');
            }
            if ($expectedRevision === null || $explicitMode === null) {
                throw new \DomainException('STALE_CONTROL');
            }
            $ownerProof = app(OwnerDirectiveService::class)->verifyAction(
                $actor, $actionKey, $ownerCode, trim($reason),
                ['feature'=>$key, 'revision'=>$expectedRevision, 'mode'=>$desiredMode]
            );
        }

        return DB::transaction(function () use ($actor, $key, $desiredMode, $desiredIntakeEnabled, $explicitMode, $reason, $expectedRevision, $ownerProof, $actionKey): array {
            $flag = FeatureFlag::where('key', $key)->lockForUpdate()->firstOrFail();
            $this->assertPermission($actor, 'platform.settings.update');
            $this->assertConnected($key);

            $isRegistryManaged = $this->registry->isConnectedKey($key);
            $policy = $isRegistryManaged ? $this->registry->requireIntakePolicy($key) : null;

            if ($expectedRevision !== null && $expectedRevision !== (int) $policy?->revision) {
                throw new \DomainException('STALE_CONTROL');
            }
            if ($ownerProof !== null) {
                if ($policy === null) {
                    throw new \DomainException('STALE_CONTROL');
                }
                try {
                    app(OwnerDirectiveService::class)->assertActionCurrent(
                        $actor, $actionKey, trim($reason),
                        ['feature'=>$key, 'revision'=>(int) $policy->revision, 'mode'=>$desiredMode], $ownerProof
                    );
                } catch (\DomainException $e) {
                    if ($e->getMessage() === 'OWNER_FORBIDDEN') {
                        throw new AuthorizationException('FORBIDDEN');
                    }
                    throw $e;
                }
            }
            $currentFlagEnabled = (bool) $flag->enabled;
            $currentMode = $policy !== null
                ? ($currentFlagEnabled ? (string) $policy->mode : ServiceControlRegistry::MODE_MAINTENANCE)
                : ($currentFlagEnabled ? ServiceControlRegistry::MODE_RUNNING : ServiceControlRegistry::MODE_MAINTENANCE);
            $currentIntakeEnabled = $currentFlagEnabled && ($policy === null || $policy->mode === ServiceControlRegistry::MODE_RUNNING);

            if ($explicitMode === null) {
                if ($currentIntakeEnabled === $desiredIntakeEnabled) {
                    return ['state' => 'unchanged', 'request_id' => null];
                }
            } elseif ($currentMode === $desiredMode && ($desiredIntakeEnabled ? $currentFlagEnabled : true)) {
                return ['state' => 'unchanged', 'request_id' => null];
            }

            if (! $desiredIntakeEnabled && ! $isRegistryManaged) {
                $this->assertSafeToDisable($key);
            }

            $immediate = false;
            if ($ownerProof !== null) {
                // The registered directive is distinct from employee approval.
                $immediate = true;
                $pending = DB::table('control_center_requests')->where('feature_key', $key)
                    ->where('status', 'pending')->where('expires_at', '>', now())->lockForUpdate()->get();
                foreach ($pending as $old) {
                    $this->closeRequest($old, $actor, trim($reason), 'superseded');
                }
            }

            if (! $immediate && $this->needsApproval($flag)) {
                $existing = DB::table('control_center_requests')
                    ->where('feature_key', $key)
                    ->where('status', 'pending')
                    ->where('expires_at', '>', now())
                    ->lockForUpdate()->first();

                if ($existing) {
                    $existingTargetMode = $existing->desired_mode
                        ?? ((bool) $existing->desired_enabled ? ServiceControlRegistry::MODE_RUNNING : ServiceControlRegistry::MODE_PAUSE_NEW);

                    if ((bool) $existing->desired_enabled !== $desiredIntakeEnabled || $existingTargetMode !== $desiredMode) {
                        throw new \DomainException('PENDING_CONFLICT');
                    }

                    return ['state' => 'pending', 'request_id' => (int) $existing->id];
                }

                $insertPayload = [
                    'feature_key' => $key,
                    'expected_enabled' => $currentIntakeEnabled,
                    'expected_revision' => $policy?->revision,
                    'desired_enabled' => $desiredIntakeEnabled,
                    'status' => 'pending',
                    'requested_by' => $actor->id,
                    'reason' => trim($reason),
                    'expires_at' => now()->addDay(),
                    'created_at' => now(),
                    'updated_at' => now(),
                ];

                if (Schema::hasColumn('control_center_requests', 'expected_mode')) {
                    $insertPayload['expected_mode'] = $currentMode;
                    $insertPayload['desired_mode'] = $desiredMode;
                }

                $id = DB::table('control_center_requests')->insertGetId($insertPayload);
                $this->event($key, 'REQUESTED', $actor->id, trim($reason), $id, [
                    'desired_mode' => $desiredMode,
                ]);

                return ['state' => 'pending', 'request_id' => (int) $id];
            }

            $before = $this->snapshot($flag, $policy);
            if ($isRegistryManaged && $policy !== null) {
                $this->applyPolicyMode($actor, $flag, $policy, $desiredMode, trim($reason));
                $afterPolicy = $this->registry->requireIntakePolicy($key);
            } else {
                $this->apply($actor, $key, $desiredIntakeEnabled, trim($reason));
                $afterPolicy = null;
            }

            $this->event($key, $desiredIntakeEnabled ? 'ENABLED' : $desiredMode, $actor->id, trim($reason), null, [
                'before' => $before,
                'owner_step_up' => $ownerProof !== null,
                'action_key' => $actionKey,
                'execution_mode' => $ownerProof !== null ? 'owner_direct' : 'staff_direct',
                'after' => $this->snapshot($flag->fresh(), $afterPolicy),
            ]);

            return ['state' => 'applied', 'request_id' => null];
        }, 3);
    }

    private function requestSnapshot(object $row): array
    {
        return [
            'id'=>(int)$row->id,'feature'=>(string)$row->feature_key,
            'status'=>(string)$row->status,'requester'=>(int)$row->requested_by,
            'expected_revision'=>$row->expected_revision === null ? null : (int)$row->expected_revision,
            'expected_enabled'=>(bool)$row->expected_enabled,'expected_mode'=>$row->expected_mode ?? null,
            'request_reason_digest'=>hash('sha256',(string)$row->reason),
            'desired_mode'=>$row->desired_mode ?? null,'desired_enabled'=>(bool)$row->desired_enabled,
            'expires_at'=>(string)$row->expires_at,'updated_at'=>(string)$row->updated_at,
        ];
    }

    public function cancel(User $actor, int $id, string $reason, ?string $ownerCode = null): void
    {
        if (mb_strlen(trim($reason)) < 20 || mb_strlen($reason) > 1000) {
            throw new \DomainException('REASON_REQUIRED');
        }
        $probe = DB::table('control_center_requests')->useWritePdo()->where('id',$id)->first();
        if (!$probe) throw new \DomainException('NOT_PENDING');
        $key = (string)$probe->feature_key;
        $action = 'service.cancel.'.$key;
        $proof = null;
        if ($ownerCode !== null) {
            if (!$this->isControlOwner($actor)) throw new AuthorizationException('FORBIDDEN');
            $proof = app(OwnerDirectiveService::class)->verifyAction($actor,$action,$ownerCode,trim($reason),$this->requestSnapshot($probe));
        }
        DB::transaction(function () use ($actor, $id, $reason, $key, $action, $proof) {
            FeatureFlag::where('key',$key)->lockForUpdate()->firstOrFail();
            $this->assertPermission($actor, 'platform.settings.update');
            $row = DB::table('control_center_requests')->where('id', $id)->where('feature_key',$key)->lockForUpdate()->first();
            if (! $row || $row->status !== 'pending' || now()->gte($row->expires_at)) {
                throw new \DomainException('NOT_PENDING');
            }
            if ($proof !== null) {
                app(OwnerDirectiveService::class)->assertActionCurrent($actor,$action,trim($reason),$this->requestSnapshot($row),$proof);
            } elseif ((int) $row->requested_by !== (int) $actor->id) {
                throw new AuthorizationException('FORBIDDEN');
            }
            $this->closeRequest($row, $actor, trim($reason), 'cancelled', [
                'action_key'=>$action,'execution_mode'=>$proof !== null ? 'owner_direct' : 'requester_cancel',
            ]);
        }, 3);
    }

    private function closeRequest(object $row, User $actor, string $reason, string $status, array $context = []): void
    {
        DB::table('control_center_requests')->where('id', $row->id)->update([
            'status'=>$status, 'review_note'=>$reason, 'reviewed_at'=>now(), 'reviewed_by'=>$actor->id, 'updated_at'=>now(),
        ]);
        $this->event($row->feature_key, strtoupper($status), $actor->id, $reason, (int) $row->id, [
            'before'=>['status'=>'pending', 'requested_by'=>$row->requested_by, 'desired_mode'=>$row->desired_mode ?? null],
            'after'=>['status'=>$status],
        ] + $context);
    }

    public function decide(User $checker, int $requestId, bool $approve, string $reason, ?string $ownerCode = null): string
    {
        if (mb_strlen(trim($reason)) < 20 || mb_strlen($reason) > 1000) {
            throw new \DomainException('REASON_REQUIRED');
        }

        $probe = DB::table('control_center_requests')->useWritePdo()->where('id',$requestId)->first();
        if (!$probe) throw new \DomainException('NOT_PENDING');
        $key = (string)$probe->feature_key;
        $action = 'service.'.($approve ? 'approve' : 'reject').'.'.$key;
        $proof = null;
        if ($ownerCode !== null) {
            if (!$this->isControlOwner($checker)) throw new AuthorizationException('FORBIDDEN');
            $proof = app(OwnerDirectiveService::class)->verifyAction($checker,$action,$ownerCode,trim($reason),$this->requestSnapshot($probe));
        }

        return DB::transaction(function () use ($checker, $requestId, $approve, $reason, $key, $action, $proof): string {
            $flag = FeatureFlag::where('key', $key)->lockForUpdate()->firstOrFail();
            $isRegistryManaged = $this->registry->isConnectedKey($key);
            $policy = $isRegistryManaged ? $this->registry->requireIntakePolicy($key) : null;
            $request = DB::table('control_center_requests')->where('id', $requestId)
                ->where('feature_key', $key)->lockForUpdate()->first();
            $this->assertPermission($checker, 'platform.control.approve');

            if (! $request || $request->status !== 'pending') {
                throw new \DomainException('NOT_PENDING');
            }
            if ($proof !== null) {
                app(OwnerDirectiveService::class)->assertActionCurrent($checker,$action,trim($reason),$this->requestSnapshot($request),$proof);
            } elseif ((int) $request->requested_by === (int) $checker->id) {
                throw new \DomainException('SELF_APPROVAL_FORBIDDEN');
            }
            if (now()->greaterThanOrEqualTo($request->expires_at)) {
                throw new \DomainException('EXPIRED');
            }

            if (! $this->needsApproval($flag)) {
                throw new \DomainException('POLICY_CHANGED');
            }
            $this->assertConnected($flag->key);

            $before = $this->snapshot($flag, $policy);
            $currentEnabled = $before['intake_enabled'];
            if ($policy !== null) {
                if ($approve && ($request->expected_revision === null
                    || (int) $request->expected_revision !== (int) $policy->revision)) {
                    throw new \DomainException('STALE_POLICY_REVISION');
                }
            }

            if ($approve && $currentEnabled !== (bool) $request->expected_enabled) {
                throw new \DomainException('STALE_STATE');
            }

            if ($approve) {
                if ($isRegistryManaged && $policy !== null) {
                    $targetMode = ! empty($request->desired_mode)
                        ? ServiceControlRegistry::normalizeMode((string) $request->desired_mode)
                        : ($request->desired_enabled ? ServiceControlRegistry::MODE_RUNNING : ServiceControlRegistry::MODE_PAUSE_NEW);
                    $this->applyPolicyMode($checker, $flag, $policy, $targetMode, (string) $request->reason);
                } else {
                    if (! $request->desired_enabled) {
                        $this->assertSafeToDisable($flag->key);
                    }
                    $this->apply($checker, $flag->key, (bool) $request->desired_enabled, (string) $request->reason);
                }
            }

            $status = $approve ? 'approved' : 'rejected';
            DB::table('control_center_requests')->where('id', $requestId)->update([
                'status' => $status,
                'reviewed_by' => $checker->id,
                'review_note' => trim($reason),
                'reviewed_at' => now(),
                'updated_at' => now(),
            ]);

            $after = $this->snapshot(
                $flag->fresh(),
                $policy === null ? null : $this->registry->requireIntakePolicy($flag->key),
            );
            $this->event($flag->key, strtoupper($status), $checker->id, trim($reason), $requestId, [
                'before' => $before, 'after' => $after,
                'action_key'=>$action,'execution_mode'=>$proof !== null ? 'owner_direct' : 'independent',
            ]);

            return $status;
        }, 3);
    }

    private function applyPolicyMode(User $actor, FeatureFlag $flag, object $policy, string $mode, string $reason): void
    {
        $updated = DB::table('control_center_policies')
            ->where('feature_key', $flag->key)
            ->where('revision', $policy->revision)
            ->update([
                'mode' => $mode,
                'revision' => $policy->revision + 1,
                'changed_by' => $actor->id,
                'reason' => $reason,
                'updated_at' => now(),
            ]);

        if ($updated !== 1) {
            throw new \DomainException('STALE_POLICY_REVISION');
        }

        if ($mode === ServiceControlRegistry::MODE_RUNNING && ! $flag->enabled) {
            $this->features->enable($actor, $flag->key, $reason);
        }
    }

    private function snapshot(FeatureFlag $flag, ?object $policy): array
    {
        return [
            'enabled' => (bool) $flag->enabled,
            'intake_enabled' => (bool) $flag->enabled && ($policy === null || $policy->mode === ServiceControlRegistry::MODE_RUNNING),
            'mode' => $policy?->mode,
            'revision' => $policy === null ? null : (int) $policy->revision,
        ];
    }

    private function assertPermission(User $actor, string $permission): void
    {
        if (! $actor->fresh()?->hasPlatformPermission($permission)) {
            throw new AuthorizationException('FORBIDDEN');
        }
    }

    private function assertSafeToDisable(string $key): void
    {
        $out = $this->features->outstandingBalance($key);
        if ((int) $out['count'] < 0) {
            throw new FeatureBalanceUnknownException($key);
        }
        if (bccomp((string) $out['amount'], '0', 4) !== 0) {
            throw new FeatureHasFundsException($key, (string) $out['amount'], (int) $out['count']);
        }
    }

    private function assertConnected(string $key): void
    {
        if (! in_array($key, $this->guardedFeatures(), true)) {
            throw new \DomainException('FEATURE_NOT_CONNECTED');
        }
    }

    private function apply(User $actor, string $key, bool $enable, string $reason): void
    {
        $enable
            ? $this->features->enable($actor, $key, $reason)
            : $this->features->disable($actor, $key, $reason);
    }

    private function event(string $key, string $action, int $actorId, string $reason, ?int $requestId = null, array $changes = []): void
    {
        DB::table('control_center_events')->insert([
            'feature_key' => $key,
            'action' => $action,
            'actor_id' => $actorId,
            'request_id' => $requestId,
            'reason' => mb_substr($reason, 0, 1000),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $this->audit->recordCritical([
            'actor_type' => 'admin',
            'actor_user_id' => $actorId,
            'subject_type' => 'feature',
            'subject_id' => $key,
            'action' => 'CONTROL_CENTER_' . $action,
            'decision_code' => strtoupper($key),
            'reason' => $reason,
            'severity' => 'warning',
            'context' => ['request_id' => $requestId] + $changes,
        ]);
    }
}
