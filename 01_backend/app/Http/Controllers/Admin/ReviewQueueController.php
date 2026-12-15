<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AmialNotification;
use App\Models\User;
use App\Services\AuditService;
use App\Services\OwnerActionPolicy;
use App\Services\OwnerDirectiveService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class ReviewQueueController extends Controller
{
    // Read permission is necessary but never sufficient to assign or close a case.
    public const AREAS = [
        'delivery'=>['تعثّر وصول الرموز','settings.update','settings.update'],
        'access'=>['مراجعة صلاحيات الموظفين','staff.view','staff.manage'],
        'limits'=>['استثناءات الحدود','customers.view','customers.limits.update'],
        'coverage'=>['الحركات دون قيود','audit.view','ops.retry'],
        'period'=>['مراجعات الإقفال','audit.view','ops.retry'],
        'charities'=>['مطابقة صرف الجمعيات','transactions.view','money.move'],
        'switches'=>['تغييرات الخدمة','settings.manage','settings.update'],
        'security'=>['حوادث الأمان','security.act','security.act'],
        'identity'=>['اختلافات موثّق','customers.view','customers.freeze'],
        'pricing'=>['اعتراضات التعرفة','fees.view','fees.update'],
        'trace'=>['تتبّع العمليات','transactions.view','tickets.manage'],
        'integrity'=>['انقطاع سجل التدقيق','audit.view','ops.retry'],
        'oversight'=>['مراجعة نشاط الموظفين','audit.view','staff.manage'],
        'archive'=>['سلامة الأرشيف','vault.view','vault.integrity.run'],
        'leadership'=>['قرارات المالك','analytics.view','settings.update'],
    ];

    public static function permissionsFor(string $area, bool $write): ?array
    {
        $rule = self::AREAS[$area] ?? null;
        if ($rule === null) {
            return null;
        }

        $permissions = ['platform.'.$rule[1]];
        if ($write && $rule[2] !== $rule[1]) {
            $permissions[] = 'platform.'.$rule[2];
        }

        return $permissions;
    }

    public static function allowed(User $actor, string $area, bool $write = false): bool
    {
        $permissions = self::permissionsFor($area, $write);
        if (! $permissions) {
            return false;
        }

        foreach ($permissions as $permission) {
            if (! $actor->hasPlatformPermission($permission)) {
                return false;
            }
        }

        return true;
    }

    private const ACTIVE_STATES = ['investigating', 'escalated', 'awaiting_evidence', 'deferred'];
    private static function canDecide(User $actor, string $area): bool
    {
        return self::allowed($actor, $area)
            && $actor->hasPlatformPermission('platform.approvals.decide');
    }

    public function index(Request $request, string $area)
    {
        $actor = $request->user();
        abort_unless(self::allowed($actor, $area), 403);
        $request->validate([
            'filter'=>'nullable|in:all,open,late,mine,escalated,awaiting_evidence,deferred,approved,rejected,cancelled,closed',
            'file'=>'nullable|integer|min:1',
        ]);
        $query = DB::table('operation_files')->useWritePdo()->where('area', 'review_'.$area);
        $selected = $request->filled('file') ? (clone $query)->where('id',$request->integer('file'))->firstOrFail() : null;
        $history = $selected ? DB::table('operation_file_events')->useWritePdo()->where('file_id',$selected->id)->orderByDesc('id')->get() : collect();
        $filter = $request->input('filter','open');
        if ($filter === 'open' || $filter === 'mine') {
            $query->whereIn('state', self::ACTIVE_STATES);
            if ($filter === 'mine') $query->where('owner_id',$actor->id);
        } elseif ($filter === 'late') {
            $query->whereIn('state', self::ACTIVE_STATES)->where('due_on','<',today()->toDateString());
        } elseif ($filter !== 'all') {
            $query->where('state',$filter);
        }
        $files = $query->orderBy('due_on')->orderBy('id')->paginate(20)->withQueryString();
        $canWrite = self::allowed($actor,$area,true);
        $makerId = $selected
            ? DB::table('operation_file_events')->useWritePdo()->where('file_id',$selected->id)->where('action','open')->orderBy('id')->value('actor_id')
            : null;
        // Missing origin evidence fails closed: no one may decide an unproven case.
        $isMaker = $selected && (! $makerId || (int)$makerId === (int)$actor->id);
        $isActive = $selected && in_array($selected->state, self::ACTIVE_STATES, true);
        $canOwnerDecide = (bool)($isActive && $makerId && $actor->isPlatformOwner() && app(\App\Services\OwnerGovernanceService::class)->allowsDirect()
            && self::canDecide($actor,$area) && OwnerActionPolicy::permitsSolo('review.approve.'.$area));
        $canDecide = (bool)($isActive && $makerId && (!$isMaker || $canOwnerDecide) && self::canDecide($actor,$area));
        $canOwnerLifecycle = (bool)($isActive && $makerId && $canWrite && $actor->isPlatformOwner() && app(\App\Services\OwnerGovernanceService::class)->allowsDirect()
            && $actor->hasPlatformPermission('platform.approvals.decide'));
        $canCancel = (bool)($isActive && $makerId && ($isMaker || $canOwnerLifecycle) && $canWrite);
        $canClose = (bool)($isActive && ((int)$selected->owner_id === (int)$actor->id || $canOwnerLifecycle) && $canWrite);
        $canReopen = (bool)($selected && $selected->state === 'closed' && $canWrite);
        $title = self::AREAS[$area][0];
        $staff = $canWrite ? User::where('type',ADMIN_TYPE)->where('is_active',1)->get(['id','type','is_active','f_name','l_name'])->filter(fn (User $user) => self::allowed($user,$area,true)) : collect();
        return response()->view('admin-views.amial.review-queue',compact(
            'actor','area','title','filter','files','selected','history','canWrite','staff',
            'makerId','isMaker','canDecide','canOwnerDecide','canOwnerLifecycle','canCancel','canClose','canReopen'
        ))->header('Cache-Control','no-store, private');
    }

    public function save(Request $request, string $area)
    {
        $actor = $request->user();
        abort_unless(self::allowed($actor,$area,true),403);
        $data = $request->validate([
            'reference'=>['required','string','max:80','regex:/^[A-Za-z0-9][A-Za-z0-9_.:\/-]*$/D'],
            'revision'=>'required|integer|min:0','owner_id'=>'required|integer|min:1',
            'due_on'=>'required|date_format:Y-m-d','note'=>'required|string|min:10|max:500',
            'action'=>'required|in:open,follow,request_info,defer,cancel,escalate,close,reopen',
            'owner_code'=>['nullable','string','regex:/^[0-9]{6}$/D'],
        ]);
        $proof = null;
        $actionKey = 'review.'.$data['action'].'.'.$area;
        if (!empty($data['owner_code'])) {
            abort_unless($actor->isPlatformOwner() && in_array($data['action'],['cancel','close'],true),403);
            try {
                $proof = app(OwnerDirectiveService::class)->verifyAction($actor,$actionKey,$data['owner_code'],$data['note'],
                    ['reference'=>strtoupper($data['reference']),'revision'=>(int)$data['revision']]);
            } catch (\DomainException $e) {
                if (in_array($e->getMessage(),['OWNER_FORBIDDEN','INDEPENDENT_APPROVAL_REQUIRED'],true)) abort(403);
                throw ValidationException::withMessages(['owner_code'=>'تعذر تأكيد هوية المالك.']);
            }
        }
        unset($data['owner_code']);
        $id = DB::transaction(function () use ($area,$actor,$data,$proof,$actionKey) {
            $key = ['area'=>'review_'.$area,'reference'=>strtoupper($data['reference'])];
            $action = $data['action'];
            $values = [
                'owner_id'=>(int)$data['owner_id'],
                'state'=>match($action) {
                    'close'=>'closed',
                    'cancel'=>'cancelled',
                    'defer'=>'deferred',
                    'request_info'=>'awaiting_evidence',
                    'escalate'=>'escalated',
                    default=>'investigating',
                },
                'revision'=>(int)$data['revision']+1,
                'due_on'=>$data['due_on'],
                'updated_at'=>now(),
            ];
            $before = null;
            if ($action === 'open') {
                if ($values['revision'] !== 1 || !DB::table('operation_files')->insertOrIgnore($key+$values+['created_at'=>now()])) {
                    throw ValidationException::withMessages(['reference'=>'المرجع مسجل بالفعل. افتح الملف الموجود للمتابعة.']);
                }
            }
            $file = DB::table('operation_files')->where($key)->lockForUpdate()->firstOrFail();
            $makerId = null;
            if ($action !== 'open') {
                if ((int)$file->revision !== (int)$data['revision']) {
                    throw ValidationException::withMessages(['revision'=>'تغيّرت حالة الملف. حدّث الصفحة وراجع آخر قرار.']);
                }
                $before = (array)$file;
                $makerId = DB::table('operation_file_events')->useWritePdo()->where('file_id',$file->id)
                    ->where('action','open')->orderBy('id')->value('actor_id');

                if ($action === 'reopen') {
                    if ($file->state !== 'closed') {
                        throw ValidationException::withMessages(['revision'=>'لا يمكن إعادة فتح ملف إلا بعد إغلاقه.']);
                    }
                } elseif (!in_array($file->state, self::ACTIVE_STATES, true)) {
                    throw ValidationException::withMessages(['revision'=>'هذا الملف حُسم نهائيًا. لا يمكن تغيير قراره.']);
                }

                if ($proof !== null) {
                    abort_unless($makerId && self::allowed($actor->fresh(),$area,true),403);
                    try {
                        app(OwnerDirectiveService::class)->assertActionCurrent($actor,$actionKey,$data['note'],
                            ['reference'=>(string)$file->reference,'revision'=>(int)$file->revision],$proof);
                    } catch (\DomainException $e) {
                        abort(403);
                    }
                }

                if ($action === 'cancel') {
                    abort_unless($makerId && ($proof !== null || (int)$makerId === (int)$actor->id),403);
                    $values['owner_id'] = (int)$file->owner_id;
                    $values['due_on'] = $file->due_on;
                }

                if ($action === 'close') {
                    abort_unless($proof !== null || (int)$file->owner_id === (int)$actor->id,403);
                    $values['due_on'] = $file->due_on;
                    $values['owner_id'] = (int)$file->owner_id;
                }
            }

            if (!in_array($action, ['close','approve','reject','cancel'], true)
                && $values['due_on'] < today()->toDateString()) {
                throw ValidationException::withMessages(['due_on'=>'اختر موعدًا اليوم أو بعده.']);
            }
            if ($action === 'defer' && $values['due_on'] <= today()->toDateString()) {
                throw ValidationException::withMessages(['due_on'=>'التأجيل يتطلب موعد متابعة مستقبليًا.']);
            }
            $reviewDecision = in_array($action,['cancel','close'],true);
            $owner = $reviewDecision ? User::find($values['owner_id']) : User::findOrFail($values['owner_id']);
            if (! $reviewDecision) {
                abort_unless(self::allowed($owner,$area,true),403);
            }
            if ($before) DB::table('operation_files')->where('id',$file->id)->update($values);
            DB::table('operation_file_events')->insert([
                'file_id'=>$file->id,'actor_id'=>$actor->id,'action'=>$action,'note'=>$data['note'],
                'created_at'=>now(),'updated_at'=>now(),
            ]);
            app(AuditService::class)->recordCritical([
                'actor_type'=>'admin','actor_user_id'=>$actor->id,'subject_type'=>'operation_file',
                'subject_id'=>$file->id,'action'=>'REVIEW_'.strtoupper($action),'decision_code'=>strtoupper($values['state']),
                'severity'=>'warning','reason'=>mb_substr($data['note'],0,240),
                'context'=>$key+['before'=>$before,'after'=>$values,'maker_id'=>$makerId ?? null,
                    'action_key'=>$actionKey,'owner_directive'=>$proof !== null,
                    'execution_mode'=>$proof !== null ? 'owner_direct' : 'staff_lifecycle'],
            ]);
            if ($owner && (bool)$owner->is_active
                && ((int)$owner->id !== (int)$actor->id
                    || in_array($action,['escalate','approve','reject','defer','request_info'],true))) {
                AmialNotification::create(['user_id'=>$owner->id,'type'=>'operations_followup',
                    'title'=>self::AREAS[$area][0],
                    'body'=>'ملف #'.$file->id.' · الحالة '.$values['state'].' · المهلة '.$values['due_on'],
                    'data'=>['area'=>$area,'file'=>$file->id]]);
            }
            return $file->id;
        },3);
        $message = match ($data['action']) {
            'defer'=>'أُجّل الملف وحددت مهلة متابعة جديدة.',
            'request_info'=>'أُعيد الملف لاستكمال المعلومات من المسؤول.',
            'cancel'=>$proof !== null ? 'ألغى المالك طلب المراجعة.' : 'ألغى منشئ الملف طلب المراجعة.',
            default=>'حُفظ قرار المتابعة في السجل.',
        };

        return redirect()->route('admin.amial.review.index',['area'=>$area,'file'=>$id,'filter'=>'all'])
            ->with('success',$message);
    }

    /**
     * Final review decision. A reviewer needs read access to this area and the
     * independent approval permission; area write permission is not required.
     * This closes the review file only and never executes the underlying domain action.
     */
    public function decide(Request $request, string $area, int $id)
    {
        $actor = $request->user();
        abort_unless(self::canDecide($actor,$area),403);
        $data = $request->validate([
            'revision'=>'required|integer|min:1',
            'decision'=>'required|in:approve,reject',
            'note'=>'required|string|min:10|max:500',
            'owner_code'=>['sometimes','required','string','regex:/^[0-9]{6}$/D'],
        ]);

        $actionKey = 'review.'.$data['decision'].'.'.$area;
        $subject = ['id'=>$id, 'revision'=>(int)$data['revision']];
        $proof = null;
        if (isset($data['owner_code'])) {
            abort_unless($actor->isPlatformOwner(),403);
            try {
                $proof = app(OwnerDirectiveService::class)->verifyAction($actor,$actionKey,$data['owner_code'],$data['note'],$subject);
            } catch (\DomainException $e) {
                if (in_array($e->getMessage(), ['OWNER_FORBIDDEN','INDEPENDENT_APPROVAL_REQUIRED'],true)) abort(403);
                throw ValidationException::withMessages(['owner_code'=>'تعذر تأكيد هوية المالك. تحقق من رمز المصادقة والسبب.']);
            }
        }
        unset($data['owner_code']);

        DB::transaction(function () use ($area,$id,$actor,$data,$actionKey,$proof) {
            $file = DB::table('operation_files')->useWritePdo()
                ->where('area','review_'.$area)->where('id',$id)->lockForUpdate()->firstOrFail();

            if ((int)$file->revision !== (int)$data['revision']) {
                throw ValidationException::withMessages(['revision'=>'تغيّرت حالة الملف. حدّث الصفحة وراجع آخر قرار.']);
            }
            if (!in_array($file->state, self::ACTIVE_STATES, true)) {
                throw ValidationException::withMessages(['revision'=>'هذا الملف حُسم نهائيًا. لا يمكن تغيير قراره.']);
            }

            $makerId = DB::table('operation_file_events')->useWritePdo()->where('file_id',$file->id)
                ->where('action','open')->orderBy('id')->value('actor_id');
            abort_unless($makerId,403);
            if ($proof !== null) {
                try {
                    app(\App\Services\FourEyesService::class)->assertRegisteredDecision(
                        [$makerId],$actor,$actionKey,$data['note'],
                        ['id'=>(int)$file->id,'revision'=>(int)$file->revision],$proof);
                } catch (\DomainException $e) {
                    abort(403);
                }
            } else {
                abort_unless((int)$makerId !== (int)$actor->id,403);
            }

            $state = $data['decision'] === 'approve' ? 'approved' : 'rejected';
            $after = ['state'=>$state,'revision'=>(int)$file->revision+1,'updated_at'=>now()];
            DB::table('operation_files')->where('id',$file->id)->update($after);
            DB::table('operation_file_events')->insert([
                'file_id'=>$file->id,'actor_id'=>$actor->id,'action'=>$data['decision'],'note'=>$data['note'],
                'created_at'=>now(),'updated_at'=>now(),
            ]);

            app(AuditService::class)->recordCritical([
                'actor_type'=>'admin','actor_user_id'=>$actor->id,'subject_type'=>'operation_file',
                'subject_id'=>$file->id,'action'=>'REVIEW_'.strtoupper($data['decision']),
                'decision_code'=>strtoupper($state),'severity'=>'warning',
                'reason'=>mb_substr($data['note'],0,240),
                'context'=>[
                    'area'=>'review_'.$area,'reference'=>$file->reference,
                    'before'=>(array)$file,'after'=>$after,'maker_id'=>(int)$makerId,
                    'action_key'=>$actionKey,'owner_directive'=>$proof !== null,
                    'execution_mode'=>$proof !== null ? 'owner_direct' : 'independent',
                ],
            ]);

            $owner = User::find($file->owner_id);
            if ($owner && (bool)$owner->is_active && (int)$owner->id !== (int)$actor->id) {
                AmialNotification::create([
                    'user_id'=>$owner->id,'type'=>'operations_followup',
                    'title'=>self::AREAS[$area][0],
                    'body'=>'حُسم ملف المراجعة #'.$file->id.' بالحالة '.$state,
                    'data'=>['area'=>$area,'file'=>$file->id],
                ]);
            }
        },3);

        $message = $data['decision'] === 'approve'
            ? ($proof !== null ? 'اعتمد المالك نتيجة ملف المراجعة. لم تُنفذ حركة مالية أو تفعيل خدمة.' : 'اعتمد المراجع المستقل نتيجة ملف المراجعة. لم تُنفذ حركة مالية أو تفعيل خدمة.')
            : 'رُفضت نتيجة ملف المراجعة وسُجل السبب. لم تُنفذ حركة مالية أو تفعيل خدمة.';

        return redirect()->route('admin.amial.review.index',['area'=>$area,'file'=>$id,'filter'=>'all'])
            ->with('success',$message);
    }

}
