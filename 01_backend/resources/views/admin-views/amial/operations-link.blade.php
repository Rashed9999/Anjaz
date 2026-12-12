@php
    $deskArea = match (true) {
        request()->routeIs('admin.disputes.*') => 'claims',
        request()->routeIs('admin.emoney.*') => 'treasury',
        request()->routeIs('admin.withdraw.*') => 'withdraw',
        request()->is('admin/amial/hub/agents*') => 'agents',
        request()->is('admin/amial/hub/settlements*') => 'deliveries',
        request()->is('admin/amial/partner-settlements*') => 'partners',
        request()->is('admin/amial/safe-payments*','admin/amial/hub/disputes*') => 'safe',
        request()->is('admin/amial/aml*') => 'aml',
        request()->is('admin/amial/recovery*') => 'recovery',
        request()->routeIs('admin.amial.surface.funds*') => 'funds',
        default => null,
    };
@endphp
@if($deskArea && auth('user')->user()?->hasPlatformPermission('platform.'.\App\Http\Controllers\Admin\OperationsDeskController::AREAS[$deskArea][2]))
    <a class="btn btn-primary mb-3" href="{{ route('admin.amial.operations.index',$deskArea) }}">إدارة التشغيل والملفات والمواعيد</a>
@endif
