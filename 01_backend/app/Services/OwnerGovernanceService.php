<?php

namespace App\Services;

use App\Models\User;
use DomainException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class OwnerGovernanceService
{
    public const KEY = 'governance.owner_mode';
    public const CHANGE = 'governance.change.mode';

    public function state(bool $locked = false): array
    {
        if ($locked && DB::transactionLevel() === 0) throw new DomainException('OWNER_FORBIDDEN');
        if (!Schema::hasTable('operational_settings')) return ['mode'=>'team','revision'=>0];
        $query = DB::table('operational_settings')->useWritePdo()->where('key',self::KEY);
        $row = ($locked ? $query->lockForUpdate() : $query)->first();
        $mode = $row ? json_decode((string)$row->value_json,true) : null;
        if (!$row || !in_array($mode,['solo','team'],true) || (int)$row->version < 1) {
            return ['mode'=>'team','revision'=>0];
        }
        return ['mode'=>$mode,'revision'=>(int)$row->version];
    }

    public function allowsDirect(): bool
    {
        return $this->state()['mode'] === 'solo';
    }

    public function assertDirective(string $action, bool $locked = false): int
    {
        $state = $this->state($locked);
        if (!$state['revision']) throw new DomainException('OWNER_GOVERNANCE_NOT_READY');
        if ($action !== self::CHANGE && $state['mode'] !== 'solo') {
            throw new DomainException('INDEPENDENT_APPROVAL_REQUIRED');
        }
        return $state['revision'];
    }

    public function change(User $actor, string $mode, int $revision, string $reason, string $code): array
    {
        if (!in_array($mode,['solo','team'],true)) throw new DomainException('INVALID_OWNER_MODE');
        $reason = trim($reason);
        $before = $this->state();
        if ($before['revision'] !== $revision || !$revision) throw new DomainException('STALE_OWNER_MODE');
        $subject = ['before'=>$before,'target'=>$mode];
        $directive = app(OwnerDirectiveService::class);
        $proof = $directive->verifyAction($actor,self::CHANGE,$code,$reason,$subject);
        return DB::transaction(function () use ($actor,$mode,$revision,$reason,$directive,$proof,$subject) {
            // Lock owner first, then governance row, same order as other directives.
            $directive->assertActionCurrent($actor,self::CHANGE,$reason,$subject,$proof);
            $before = $this->state(true);
            if ($before['revision'] !== $revision) throw new DomainException('STALE_OWNER_MODE');
            if ($before['mode'] === $mode) return $before;
            $after = ['mode'=>$mode,'revision'=>$revision+1];
            $changed = DB::table('operational_settings')->where('key',self::KEY)->where('version',$revision)->update([
                'value_json'=>json_encode($mode),'version'=>$after['revision'],'updated_by'=>$actor->id,
                'reason'=>$reason,'updated_at'=>now(),
            ]);
            if ($changed !== 1) throw new DomainException('STALE_OWNER_MODE');
            DB::table('operational_setting_histories')->insert([
                'setting_key'=>self::KEY,'version'=>$after['revision'],'before_summary'=>$before['mode'],
                'after_summary'=>$mode,'changed_by'=>$actor->id,'reason'=>$reason,'created_at'=>now(),
            ]);
            app(AuditService::class)->recordCritical([
                'actor_type'=>'admin','actor_user_id'=>$actor->id,'subject_type'=>'operational_setting',
                'subject_id'=>self::KEY,'action'=>'OWNER_GOVERNANCE_CHANGED','decision_code'=>'OK',
                'reason'=>$reason,'severity'=>'critical','context'=>['before'=>$before,'after'=>$after,'action_key'=>self::CHANGE],
            ]);
            return $after;
        },3);
    }
}
