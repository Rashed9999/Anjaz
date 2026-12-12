<?php

namespace App\Services;

use App\Models\Agent\AgentCashTill;
use Illuminate\Support\Facades\DB;

final class OperationReminderService
{
    public function run(): void
    {
        $now = now();
        foreach (DB::table('operation_controls')->whereNotNull('settings')
            ->where(fn ($q)=>$q->where('scope','like','partner:%')->orWhere('scope','like','agent:%'))->cursor() as $row) {
            $rule = json_decode($row->settings,true,512,JSON_THROW_ON_ERROR);
            if (empty($rule['frequency']) || empty($rule['at']) || ($rule['paused'] ?? false)) continue;
            if ($now->format('H:i') < $rule['at']) continue;
            if ($rule['frequency'] === 'weekly' && (int)$rule['weekday'] !== (int)$now->format('N')) continue;
            [$kind,$id] = explode(':',$row->scope);
            $agent = $kind === 'agent';
            $area = $agent ? 'deliveries' : 'partners';
            $query = $agent
                ? DB::table('agent_settlements')->where('agent_user_id',$id)->where('status','pending')
                : DB::table('settlements')->where('destination_partner_id',$id)->whereIn('status',['approved','processing','pending_approval']);
            $owner = DB::table('audit_decisions')->where('subject_type','operation_control')
                ->where('subject_id',$row->scope)->where('decision_code','APPROVE')->latest('id')->value('actor_user_id');
            if ($owner) {
                $query->select('id')->chunkById(100,function ($items) use ($area,$owner,$now) {
                    foreach ($items as $item) {
                        DB::table('operation_files')->insertOrIgnore([
                            'area'=>$area,'reference'=>(string)$item->id,'owner_id'=>$owner,
                            'state'=>'scheduled','revision'=>1,'due_on'=>$now->toDateString(),
                            'created_at'=>$now,'updated_at'=>$now,
                        ]);
                    }
                });
            }
            $this->alert($agent ? 'deliveries':'partners',$row->scope, 'موعد مراجعة تسويات '.($agent?'الوكيل':'الشريك').' #'.$id.' · '.$rule['at']);
        }
        foreach (AgentCashTill::where('min_cash_alert','>',0)->whereColumn('cash_on_hand','<','min_cash_alert')->cursor() as $till) {
            $this->alert('agents','low-'.$till->branch_id,'السيولة دون الحد الأدنى في الفرع #'.$till->branch_id);
        }
        foreach (DB::table('operation_files')->whereNotIn('state',['closed','reconciled'])
            ->where('due_on','<',$now->toDateString())->cursor() as $file) {
            $this->alert($file->area,'deadline-'.$file->id,'انقضت مهلة الملف #'.$file->id.' · المسؤول #'.$file->owner_id);
        }
    }

    private function alert(string $area, string $key, string $message): void
    {
        DB::table('operation_alerts')->insertOrIgnore([
            'fingerprint'=>hash('sha256',$area.'|'.$key.'|'.today()->toDateString()),
            'area'=>$area,'message'=>$message,'created_at'=>now(),
        ]);
    }
}
