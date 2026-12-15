<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\{AccountRecoveryRequest, AccountSecurityEvent, AgentSettlement, AmialNotification, Dispute, FamilyFund, FamilyFundTransaction, PendingTransfer, SafePayment, Settlement, SettlementPartner, User, WithdrawalMethod, WithdrawalRequest, WithdrawRequest};
use App\Models\Agent\AgentBranch;
use App\Models\Aml\AmlInvestigation;
use App\Models\Ledger\LedgerJournalEntry;
use App\Services\{AmlInvestigationService, AuditService, OperationControl, PlatformTreasuryService};
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

final class OperationsDeskController extends Controller
{
    // Each queue has its own read permission and execution permission.
    public const AREAS = [
        'claims'=>['بلاغات التحويل', Dispute::class,'transactions.view','disputes.decide'],
        'treasury'=>['الإصدار', LedgerJournalEntry::class,'money.view','treasury.issue'],
        'withdraw'=>['سحب الوسائل', WithdrawRequest::class,'audit.view','money.move'],
        'counter'=>['سحب الوكلاء', WithdrawalRequest::class,'money.view','money.move'],
        'agents'=>['العهد والسيولة', User::class,'money.view','settlements.decide'],
        'deliveries'=>['تسويات الوكلاء', AgentSettlement::class,'money.view','settlements.decide'],
        'partners'=>['تسويات الشركاء', Settlement::class,'money.view','settlements.decide'],
        'safe'=>['الدفع الآمن', SafePayment::class,'transactions.view','disputes.decide'],
        'aml'=>['تحقيقات الامتثال', AmlInvestigation::class,'aml.investigate','aml.decide'],
        'recovery'=>['الاستعادة', AccountRecoveryRequest::class,'recovery.view','recovery.approve'],
        'funds'=>['الصناديق', FamilyFund::class,'transactions.view','money.move'],
    ];

    private function authorizeArea(string $area, bool $write = false): void
    {
        abort_unless(isset(self::AREAS[$area]), 404);
        $actor = auth('user')->user();
        abort_unless($actor?->hasPlatformPermission('platform.'.self::AREAS[$area][2]), 403);
        if ($write) {
            abort_unless($actor->hasPlatformPermission('platform.'.self::AREAS[$area][3]), 403);
        }
    }

    private function query(string $area)
    {
        $model = self::AREAS[$area][1];
        $q = $model::query();
        return match ($area) {
            'treasury' => $q->where('source_type', 'treasury_issuance'),
            'agents' => $q->where('type', AGENT_TYPE),
            default => $q,
        };
    }

    private function scopes(string $area, $record = null): array
    {
        if (!$record) {
            return match ($area) {
                'treasury' => ['issuance:YER'=>'الخزينة · YER'] + collect(PlatformTreasuryService::FUNDING_SOURCES)
                    ->mapWithKeys(fn ($src,$key) => ['source:'.$key=>$src['label']])->all(),
                'withdraw' => ['withdraw:all'=>'كل مسارات السحب','method:customer'=>'عبر الوكيل · عميل','method:merchant'=>'عبر الوكيل · تاجر']
                    + WithdrawalMethod::all()->mapWithKeys(fn ($m) => ['method:'.$m->id=>$m->method_name])->all(),
                default => [],
            };
        }
        $id = $record->id;
        return match ($area) {
            'agents'=>['deposit:'.$id=>'إيداع الوكيل','cashout:'.$id=>'سحب الوكيل','agent:'.$id=>'تسويات الوكيل'],
            'deliveries'=>['agent:'.$record->agent_user_id=>'كل تسويات الوكيل #'.$record->agent_user_id],
            'partners'=>['partner:'.$record->destination_partner_id=>'كل تسويات الشريك #'.$record->destination_partner_id],
            'funds'=>['contribute:'.$id=>'الإيداع','disburse:'.$id=>'السحب']
                + FamilyFundTransaction::where('fund_id',$id)->where('status','pending_approval')->get()
                    ->mapWithKeys(fn ($tx)=>['fund_tx:'.$tx->id=>'صرف متنازع عليه #'.$tx->id.' · '.$tx->amount])->all(),
            'counter'=>$record->status === 'pending' ? ['payout:agent-'.$id=>'صرف هذا الطلب عبر الوكيل'] : [],
            'withdraw'=>$record->request_status === 'pending' ? ['payout:method-'.$id=>'صرف هذا الطلب'] : [],
            'safe'=>$record->status === 'disputed' ? ['escrow:'.$id=>'تأجيل حسم الضمان'] : [],
            'aml'=>$this->heldTransfer($record),
            default=>[],
        };
    }

    private function heldTransfer($record): array
    {
        if ($record->opened_from !== 'flagged_transaction') return [];
        $flag = \App\Models\Aml\AmlFlaggedTransaction::where('flag_ulid',$record->source_ulid)->first();
        if (!$flag?->transaction_ulid) return [];
        $transfer = PendingTransfer::where('transfer_ulid',$flag->transaction_ulid)->where('status','holding')
            ->where('sender_user_id',$record->subject_user_id)->where('amount',$flag->amount)->first();
        return $transfer ? ['transfer:'.$transfer->id=>'التحويل المحجوز '.$transfer->transfer_ulid] : [];
    }

    public function index(Request $request, string $area)
    {
        $this->authorizeArea($area);
        $data = $request->validate([
            'id'=>'nullable|integer|min:1','from'=>'nullable|date_format:Y-m-d','to'=>'nullable|date_format:Y-m-d',
            'source'=>'nullable|string|max:64','party'=>'nullable|integer|min:1','filter'=>'nullable|in:late,open,flagged',
        ]);
        $q = $this->query($area);
        if ($request->filled('from')) $q->where('created_at','>=',$data['from']);
        if ($request->filled('to')) $q->where('created_at','<',\Illuminate\Support\Carbon::parse($data['to'])->addDay());
        if ($area === 'treasury' && $request->filled('source')) $q->where('metadata->funding_source',$data['source']);
        if ($area === 'deliveries' && $request->filled('party')) $q->where('agent_user_id',$data['party']);
        if ($area === 'partners' && $request->filled('party')) $q->where('destination_partner_id',$data['party']);
        $filter = $data['filter'] ?? null;
        if ($filter === 'flagged') {
            $q->whereIn('id',DB::table('operation_files')->where('area',$area)->where('state','escalated')->select('reference'));
        } elseif ($filter) {
            $column = $area === 'withdraw' ? 'request_status' : 'status';
            $pending = match ($area) {
                'claims'=>['pending','approved'], 'safe'=>['disputed'], 'recovery'=>['pending_review','pending_otp'],
                'partners'=>['processing','pending_approval','approved'],'funds'=>['frozen'],
                'aml'=>['open','investigating','reopened','pending_decision'], default=>['pending'],
            };
            if (!in_array($area,['agents','treasury'],true)) $q->whereIn($column,$pending);
            if ($filter === 'late') {
                $q->where(function ($q) use ($area) {
                    $q->where('created_at','<',now()->subDay())->orWhereIn('id',DB::table('operation_files')
                        ->where('area',$area)->where('state','!=','closed')->where('due_on','<',today())->select('reference'));
                });
            }
        }
        if ($area === 'deliveries' && $request->boolean('csv')) {
            abort_unless($request->filled('party'),422);
            return response()->streamDownload(function () use ($q) {
                $out = fopen('php://output','w');
                fwrite($out,"\xEF\xBB\xBF");
                fputcsv($out,['الوكيل','التسوية','التاريخ','المبلغ','العمولة','الحالة','مرجع القيد'],',','"','');
                foreach ($q->lazyById() as $s) {
                    $line = [$s->agent_user_id,$s->settlement_ulid,$s->created_at,$s->amount,$s->commission_amount,$s->status,$s->ledger_entry_ulid];
                    fputcsv($out,array_map(fn ($x)=>preg_match('/^\s*[=+@-]/u',(string)$x) ? "'".$x : (string)$x,$line),',','"','');
                }
                fclose($out);
            },'agent-'.$data['party'].'.csv',['Content-Type'=>'text/csv; charset=UTF-8','Cache-Control'=>'no-store']);
        }

        $summary = match ($area) {
            'treasury'=> (clone $q)->selectRaw('currency, COUNT(*) AS volume, SUM(total_amount) AS total')->groupBy('currency')->get(),
            'partners'=> (clone $q)->whereIn('status',['approved','processing'])
                ->selectRaw('destination_partner_id, currency, status, COUNT(*) AS volume, SUM(amount) AS total')
                ->groupBy('destination_partner_id','currency','status')->get(),
            'counter'=> (clone $q)->where('status','pending')->selectRaw('COUNT(*) AS volume, SUM(total_debit) AS total')->get(),
            'withdraw'=> (clone $q)->where('request_status','pending')->selectRaw('COUNT(*) AS volume, SUM(amount + COALESCE(admin_charge,0)) AS total')->get(),
            default=>collect(),
        };
        $items = $q->orderByDesc('id')->paginate(15)->withQueryString();
        $record = $request->filled('id') ? $this->query($area)->findOrFail($data['id']) : null;
        $scopes = $this->scopes($area) + ($record ? $this->scopes($area,$record) : []);
        $policies = DB::table('operation_controls')->whereIn('scope',array_keys($scopes))->get()->keyBy('scope');
        $files = DB::table('operation_files')->where('area',$area)->whereIn('reference',
            $items->pluck('id')->push($record?->id)->filter()->map(fn ($id)=>(string)$id))->get()->keyBy('reference');
        $file = $record ? $files->get($record->id) : null;
        $events = $file ? DB::table('operation_file_events')->where('file_id',$file->id)->latest('id')->get() : collect();
        $alerts = DB::table('operation_alerts')->where('area',$area)->latest('created_at')->limit(15)->get();
        $actor = auth('user')->user();
        $canAct = $actor->hasPlatformPermission('platform.'.self::AREAS[$area][3]);
        $ownerDirect = $actor->isPlatformOwner()
            && app(\App\Services\OwnerGovernanceService::class)->allowsDirect();
        $ownerStepUpReady = $ownerDirect && (bool) $actor->two_factor_enabled
            && (bool) $actor->two_factor_confirmed_at && (bool) $actor->two_factor_secret;
        $areas = array_filter(self::AREAS,fn ($item)=>$actor->hasPlatformPermission('platform.'.$item[2]));
        return response()->view('admin-views.amial.operations-desk', compact('area','areas','actor','canAct','ownerDirect','ownerStepUpReady','record','items','files','file','events','summary','scopes','policies','alerts')
            + $this->details($area,$record))->header('Cache-Control','private, no-store');
    }

    public function policy(Request $request, string $area)
    {
        $this->authorizeArea($area,true);
        $data = $request->validate([
            'id'=>'nullable|integer|min:1','scope'=>'required|string|max:120',
            'revision'=>'required|integer|min:0','action'=>'required|in:pause,propose,approve,reject',
            'owner_code'=>['nullable','string','regex:/^(?:[0-9]{6}|[A-Fa-f0-9]{4}-[A-Fa-f0-9]{4})$/D'],
            'reason'=>'required|string|min:8|max:240','cap'=>['nullable','regex:/^[0-9]{1,12}(\.[0-9]{1,4})?$/'],
            'daily'=>['nullable','regex:/^[0-9]{1,12}(\.[0-9]{1,4})?$/'],
            'opens'=>'nullable|required_with:closes|date_format:H:i','closes'=>'nullable|required_with:opens|date_format:H:i|different:opens',
            'frequency'=>'nullable|in:daily,weekly','weekday'=>'nullable|required_if:frequency,weekly|integer|between:1,7',
            'at'=>'nullable|required_with:frequency|date_format:H:i','until'=>'nullable|date_format:Y-m-d|after_or_equal:today',
        ]);
        $record = $request->filled('id') ? $this->query($area)->findOrFail($data['id']) : null;
        $scope = $data['scope'];
        abort_unless(isset($this->scopes($area,$record)[$scope]),403);
        $kind = explode(':',$scope)[0];
        $fields = in_array($kind,['transfer','payout','fund_tx','escrow'],true) ? [] : ['cap','opens','closes'];
        if (in_array($kind,['issuance','deposit','cashout'],true)) $fields[] = 'daily';
        if (in_array($kind,['agent','partner'],true)) $fields = [...$fields,'frequency','weekday','at'];
        if ($kind === 'escrow' && $data['action'] === 'pause') {
            $request->validate(['until'=>'required|date_format:Y-m-d|after_or_equal:today']);
            $fields = ['until'];
        }
        $values = $data['action'] === 'pause'
            ? ($kind === 'escrow' ? ['until'=>$data['until']] : [])
            : ['paused'=>false] + array_filter($request->only($fields),fn ($value)=>$value!==null);
        $actor = auth('user')->user();
        $proof = null;
        $ownerDecision = in_array($data['action'], ['approve', 'reject'], true);
        $ownerDirect = $actor->isPlatformOwner()
            && app(\App\Services\OwnerGovernanceService::class)->allowsDirect();
        try {
            // In solo mode the owner is the final signer. Require fresh TOTP
            // for both approval and rejection, even when another person made
            // the proposal. The proof binds the exact scope/revision/maker/settings.
            if ($ownerDirect && $ownerDecision && empty($data['owner_code'])) {
                throw ValidationException::withMessages([
                    'owner_code' => 'أدخل رمز المصادقة الثنائية لاعتماد أو رفض المقترح بقرار المالك.',
                ]);
            }
            if (!empty($data['owner_code'])) {
                abort_unless($actor->isPlatformOwner() && $ownerDecision, 403);
                $row = DB::table('operation_controls')->useWritePdo()->where('scope',$scope)->first();
                abort_unless($row && $row->proposal !== null,422);
                $proof = app(\App\Services\OwnerDirectiveService::class)->verifyAction(
                    $actor,'operation.'.$data['action'].'.'.$kind,$data['owner_code'],$data['reason'],
                    OperationControl::decisionSubject($scope,$row));
            }
            OperationControl::change($scope,$actor,(int)$data['revision'],$data['action'],$data['reason'],$values,$proof);
        } catch (\DomainException $e) {
            throw ValidationException::withMessages(['action'=>'تعذّر التحقق من قرار المالك أو تغيّرت السياسة.']);
        }
        return back()->with('success','حُفظ القرار. تظل السياسة السابقة نافذة حتى اعتماد أي مقترح جديد.');
    }

    private function details(string $area, $record): array
    {
        $out = [];
        if ($area === 'treasury') {
            $out['coverage'] = DB::table('ledger_accounts')
                ->selectRaw("currency, SUM(CASE WHEN account_code IN ('TREASURY_CASH_RESERVE','TREASURY_BANK') THEN current_balance ELSE 0 END) AS reserve,
                    SUM(CASE WHEN account_type = 'liability' AND owner_user_id IS NOT NULL THEN current_balance ELSE 0 END) AS liabilities")
                ->groupBy('currency')->get();
        }
        if ($area === 'agents') {
            $out['branches'] = AgentBranch::with('till')->when($record,fn ($q)=>$q->where('agent_user_id',$record->id))
                ->orderBy('id')->paginate(60,['*'],'branches')->withQueryString();
        }
        if ($area === 'recovery') {
            $out['pinEvents'] = AccountSecurityEvent::pinEvents()->latest('id')->limit(20)->get();
        }
        if (!$record) return $out;
        if ($area === 'claims') {
            $out['movements'] = \App\Models\Transaction::where('transaction_id',$record->trx_id)
                ->orWhere('ref_trans_id',$record->trx_id)->orderBy('id')->limit(100)->get();
        }
        if ($area === 'aml') {
            $out['movements'] = \App\Models\Transaction::where('user_id',$record->subject_user_id)
                ->latest('id')->limit(50)->get();
        }
        if ($area === 'funds') {
            $out['members'] = $record->members()->paginate(25,['*'],'members')->withQueryString();
        }
        if ($area === 'recovery') {
            $out['security'] = AccountSecurityEvent::where('user_id',$record->user_id)->latest('id')->limit(40)->get();
            $out['account'] = User::find($record->user_id);
            $out['applied'] = AccountSecurityEvent::where('user_id',$record->user_id)
                ->where('event_type','PHONE_CHANGED')->where('metadata->request_ulid',$record->request_ulid)->exists();
        }
        if ($area === 'agents') {
            $out['profile'] = \App\Models\AgentProfile::where('user_id',$record->id)->first();
        }
        if ($area === 'deliveries') {
            $out['handover'] = DB::table('cash_handovers')->where('settlement_ulid',$record->settlement_ulid)->get();
        }
        if ($area === 'partners') {
            $out['partner'] = SettlementPartner::find($record->destination_partner_id);
        }

        return $out;
    }

    public function note(Request $request, string $area, int $id)
    {
        $this->authorizeArea($area,true);
        $data = $request->validate([
            'revision'=>'required|integer|min:0', 'owner_id'=>'required|integer|min:1',
            'due_on'=>'required|date_format:Y-m-d|after_or_equal:today',
            'note'=>'required|string|min:8|max:500',
            'action'=>['required',Rule::in(['investigate','escalate','request_first','request_second','failed','reconcile','close'])],
            'proof'=>'nullable|file|mimes:pdf,png,jpg,jpeg|max:5120',
        ]);
        $actor = auth('user')->user();
        $owner = User::findOrFail($data['owner_id']);
        abort_unless($owner->hasPlatformPermission('platform.'.self::AREAS[$area][3])
            && $owner->hasPlatformPermission('platform.'.self::AREAS[$area][2]),403);
        $upload = $request->file('proof');
        $digest = $upload ? hash_file('sha256',$upload->getRealPath()) : null;
        $path = $upload?->store('operation-evidence','private');
        if ($upload && !$path) throw ValidationException::withMessages(['proof'=>'تعذّر حفظ المستند.']);
        try {
            DB::transaction(function () use ($area,$id,$data,$actor,$owner,$path,$digest) {
                $record = $this->query($area)->lockForUpdate()->findOrFail($id);
                $key = ['area'=>$area,'reference'=>(string)$id];
                $files = DB::table('operation_files')->where($key);
                $before = $files->lockForUpdate()->first();
                if ((int)($before?->revision ?? 0) !== (int)$data['revision']) {
                    throw ValidationException::withMessages(['revision'=>'سبق تعديل الملف. حدّث الصفحة.']);
                }
                $action = $data['action'];
                $state = match ($action) {
                    'escalate'=>'escalated','close'=>'closed','request_first','request_second'=>'awaiting_evidence',
                    'failed'=>'failed','reconcile'=>'reconciled',default=>'investigating',
                };
                if ($action === 'close') abort_unless($before && $before->state !== 'closed' && (int)$before->owner_id === (int)$actor->id,403);
                if ($area === 'aml' && (int)$record->assigned_officer_id !== (int)$owner->id) {
                    app(AmlInvestigationService::class)->assign($record,$owner,$actor);
                }
                if (str_starts_with($action,'request_')) {
                    $parties = match ($area) {
                        'claims'=>[$record->sender_id,$record->disputed_user_id],
                        'safe'=>[$record->buyer_user_id,$record->seller_user_id],
                        'agents'=>[$record->id], 'deliveries'=>[$record->agent_user_id],
                        'counter'=>[$record->customer_user_id], 'withdraw'=>[$record->user_id],
                        default=>[],
                    };
                    $target = $parties[$action === 'request_first' ? 0 : 1] ?? null;
                    abort_unless($target,422);
                    $document = match ($area) {
                        'safe','deliveries'=>'إثبات التسليم أو الاستلام','agents'=>'إثبات الجرد',
                        'claims'=>'سند العملية محل البلاغ',default=>'سند السحب',
                    };
                    AmialNotification::create([
                        'user_id'=>$target,'type'=>'evidence_request','title'=>'طلب استكمال مستند',
                        'body'=>"يرجى تقديم {$document} عبر الدعم الرسمي حتى {$data['due_on']}. لا ترسل رموز الدخول.",
                        'data'=>$key,
                    ]);
                }
                if ($action === 'failed' && in_array($area,['withdraw','counter'],true)) {
                    $pending = $area === 'withdraw' ? $record->request_status : $record->status;
                    abort_unless($pending === 'pending',422);
                    $scope = 'payout:'.($area === 'withdraw' ? 'method-' : 'agent-').$id;
                    $control = OperationControl::row($scope);
                    OperationControl::change($scope,$actor,$control->revision,'pause',mb_substr($data['note'],0,240));
                }
                $changes = ['state'=>$state,'owner_id'=>$owner->id,'due_on'=>$data['due_on'],
                    'revision'=>(int)$data['revision']+1,'updated_at'=>now()];
                if ($before) {
                    $files->update($changes);
                    $fileId = $before->id;
                } else {
                    $fileId = DB::table('operation_files')->insertGetId($key+$changes+['created_at'=>now()]);
                }
                if ((int)$owner->id !== (int)$actor->id || $action === 'escalate') {
                    AmialNotification::create([
                        'user_id'=>$owner->id, 'type'=>'operations_followup', 'title'=>'متابعة تشغيلية',
                        'body'=>'ملف #'.$fileId.' · '.self::AREAS[$area][0].' · المهلة '.$data['due_on'],
                        'data'=>$key,
                    ]);
                }
                DB::table('operation_file_events')->insert([
                    'file_id'=>$fileId,'actor_id'=>$actor->id,'action'=>$action,'note'=>$data['note'],
                    'path'=>$path,'digest'=>$digest,'created_at'=>now(),'updated_at'=>now(),
                ]);
                app(AuditService::class)->recordCritical([
                    'actor_type'=>'admin','actor_user_id'=>$actor->id,'subject_type'=>'operation_file',
                    'subject_id'=>$fileId,'action'=>'FILE_'.strtoupper($action),'decision_code'=>strtoupper($state),
                    'reason'=>mb_substr($data['note'],0,240),'severity'=>'warning',
                    'context'=>$key+['before'=>$before?->state,'after'=>$state,'owner'=>$owner->id,
                        'due'=>$changes['due_on'],'sha256'=>$digest],
                ]);
            },3);
        } catch (\Throwable $e) {
            if ($path) Storage::disk('private')->delete($path);
            throw $e;
        }
        return back()->with('success','سُجلت المتابعة دون تعديل الرصيد أو إعادة الصرف.');
    }

    public function handover(string $area, int $id)
    {
        abort_unless($area === 'deliveries',404);
        $this->authorizeArea($area,true);
        $row = DB::table('cash_handovers')->find($id);
        abort_unless($row && $row->settlement_ulid && AgentSettlement::where('settlement_ulid',$row->settlement_ulid)->exists(),404);
        $path = (string) $row->evidence_path;
        abort_unless(preg_match('~^(?:cash-handovers|handovers)/[a-zA-Z0-9_/-]+\.(?:jpg|jpeg|png|pdf)$~iD',$path),404);
        $disk = Storage::disk('private');
        abort_unless($disk->exists($path),404);
        app(AuditService::class)->recordCritical([
            'actor_type'=>'admin','actor_user_id'=>auth('user')->id(),'subject_type'=>'cash_handover',
            'subject_id'=>$row->handover_ulid,'action'=>'HANDOVER_EVIDENCE_READ','decision_code'=>'DOWNLOADED',
        ]);
        return $disk->download($path,null,['Cache-Control'=>'no-store','X-Content-Type-Options'=>'nosniff']);
    }

    public function evidence(string $area, int $event)
    {
        $this->authorizeArea($area,true);
        $row = DB::table('operation_file_events as e')->join('operation_files as f','f.id','=','e.file_id')
            ->where('f.area',$area)->where('e.id',$event)->first(['e.path','e.digest','e.file_id']);
        abort_unless($row?->path && str_starts_with($row->path,'operation-evidence/'),404);
        $disk = Storage::disk('private');
        abort_unless($disk->exists($row->path) && hash_equals($row->digest,hash_file('sha256',$disk->path($row->path))),409);
        app(AuditService::class)->recordCritical([
            'actor_type'=>'admin','actor_user_id'=>auth('user')->id(),'subject_type'=>'operation_file',
            'subject_id'=>$row->file_id,'action'=>'EVIDENCE_READ','decision_code'=>'DOWNLOADED','context'=>['event'=>$event],
        ]);
        return $disk->download($row->path,'proof-'.$event.'.'.pathinfo($row->path,PATHINFO_EXTENSION),
            ['Cache-Control'=>'no-store','X-Content-Type-Options'=>'nosniff']);
    }
}
