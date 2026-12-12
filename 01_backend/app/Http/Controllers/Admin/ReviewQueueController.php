<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AmialNotification;
use App\Models\User;
use App\Services\AuditService;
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

    public function index(Request $request, string $area)
    {
        $actor = $request->user();
        abort_unless(self::allowed($actor, $area), 403);
        $request->validate(['filter'=>'nullable|in:all,open,late,mine,escalated','file'=>'nullable|integer|min:1']);
        $query = DB::table('operation_files')->useWritePdo()->where('area', 'review_'.$area);
        $selected = $request->filled('file') ? (clone $query)->where('id',$request->integer('file'))->firstOrFail() : null;
        $history = $selected ? DB::table('operation_file_events')->useWritePdo()->where('file_id',$selected->id)->orderByDesc('id')->get() : collect();
        $filter = $request->input('filter','open');
        if ($filter !== 'all') $query->where('state','!=','closed');
        if ($filter === 'mine') $query->where('owner_id',$actor->id);
        if ($filter === 'late') $query->where('due_on','<',today()->toDateString());
        if ($filter === 'escalated') $query->where('state','escalated');
        $files = $query->orderBy('due_on')->orderBy('id')->paginate(20)->withQueryString();
        $canWrite = self::allowed($actor,$area,true);
        $title = self::AREAS[$area][0];
        $staff = $canWrite ? User::where('type',ADMIN_TYPE)->where('is_active',1)->get(['id','type','is_active','f_name','l_name'])->filter(fn (User $user) => self::allowed($user,$area,true)) : collect();
        return response()->view('admin-views.amial.review-queue',compact('actor','area','title','filter','files','selected','history','canWrite','staff'))
            ->header('Cache-Control','no-store, private');
    }

    public function save(Request $request, string $area)
    {
        $actor = $request->user();
        abort_unless(self::allowed($actor,$area,true),403);
        $data = $request->validate([
            'reference'=>['required','string','max:80','regex:/^[A-Za-z0-9][A-Za-z0-9_.:\/-]*$/D'],
            'revision'=>'required|integer|min:0','owner_id'=>'required|integer|min:1',
            'due_on'=>'required|date_format:Y-m-d','note'=>'required|string|min:10|max:500',
            'action'=>'required|in:open,follow,escalate,close,reopen',
        ]);
        $id = DB::transaction(function () use ($area,$actor,$data) {
            $key = ['area'=>'review_'.$area,'reference'=>strtoupper($data['reference'])];
            $action = $data['action'];
            $values = ['owner_id'=>(int)$data['owner_id'],'state'=>match($action) {
                'close'=>'closed','escalate'=>'escalated',default=>'investigating',
            },'revision'=>(int)$data['revision']+1,'due_on'=>$data['due_on'],'updated_at'=>now()];
            $before = null;
            if ($action === 'open') {
                if ($values['revision'] !== 1 || !DB::table('operation_files')->insertOrIgnore($key+$values+['created_at'=>now()])) {
                    throw ValidationException::withMessages(['reference'=>'المرجع مسجل بالفعل. افتح الملف الموجود للمتابعة.']);
                }
            }
            $file = DB::table('operation_files')->where($key)->lockForUpdate()->firstOrFail();
            if ($action !== 'open') {
                if ((int)$file->revision !== (int)$data['revision'] || (($file->state === 'closed') !== ($action === 'reopen'))) {
                    throw ValidationException::withMessages(['revision'=>'تغيّرت حالة الملف. راجع آخر قرار قبل المتابعة.']);
                }
                $before = (array)$file;
                if ($action === 'close') {
                    abort_unless((int)$file->owner_id === (int)$actor->id,403);
                    $values['due_on'] = $file->due_on;
                    $values['owner_id'] = $actor->id;
                }
            }
            if ($action !== 'close' && $values['due_on'] < today()->toDateString()) {
                throw ValidationException::withMessages(['due_on'=>'اختر موعدًا اليوم أو بعده.']);
            }
            $owner = User::findOrFail($values['owner_id']);
            abort_unless(self::allowed($owner,$area,true),403);
            if ($before) DB::table('operation_files')->where('id',$file->id)->update($values);
            DB::table('operation_file_events')->insert([
                'file_id'=>$file->id,'actor_id'=>$actor->id,'action'=>$action,'note'=>$data['note'],
                'created_at'=>now(),'updated_at'=>now(),
            ]);
            app(AuditService::class)->recordCritical([
                'actor_type'=>'admin','actor_user_id'=>$actor->id,'subject_type'=>'operation_file',
                'subject_id'=>$file->id,'action'=>'REVIEW_'.strtoupper($action),'decision_code'=>strtoupper($values['state']),
                'severity'=>'warning','reason'=>mb_substr($data['note'],0,240),
                'context'=>$key+['before'=>$before,'after'=>$values],
            ]);
            if ((int)$owner->id !== (int)$actor->id || $action === 'escalate') {
                AmialNotification::create(['user_id'=>$owner->id,'type'=>'operations_followup',
                    'title'=>self::AREAS[$area][0],'body'=>'ملف #'.$file->id.' · المهلة '.$values['due_on'],
                    'data'=>['area'=>$area,'file'=>$file->id]]);
            }
            return $file->id;
        },3);
        return redirect()->route('admin.amial.review.index',['area'=>$area,'file'=>$id,'filter'=>'all'])
            ->with('success','حُفظ قرار المتابعة في السجل.');
    }
}
