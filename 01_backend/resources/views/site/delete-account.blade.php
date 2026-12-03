@extends('site.layout')
@section('title', 'طلب حذف حساب أميال باي')
@section('desc', 'قدّم طلب حذف حساب أميال باي وبياناته من خارج التطبيق.')
@section('body')
<section class="section"><div class="wrap prose">
    <h1>طلب حذف حساب أميال باي وبياناته</h1>
    <p>أدخل رقم الهاتف المسجل. يراجع الدعم الطلب ويتحقق من هوية صاحب الحساب عبر قناة مسجلة قبل التنفيذ. لا ترسل رمز الدخول أو رمز التحقق.</p>
    @if(session('deletion_submitted'))
        <p role="status">استلمنا طلبك. إذا كان الرقم مرتبطًا بحساب عميل، فسيتابع فريق الدعم الطلب مع صاحبه.</p>
    @else
        <form method="post" action="{{ route('site.delete-account.submit') }}">
            @csrf
            <label for="phone">رقم الهاتف المسجل مع مفتاح البلد</label>
            <input id="phone" name="phone" type="tel" autocomplete="tel" dir="ltr" placeholder="+967…" maxlength="16" required>
            @error('phone') <p role="alert">أدخل رقم هاتف صحيحًا بالأرقام من 0 إلى 9.</p> @enderror
            <button class="btn btn-primary" type="submit">إرسال طلب الحذف</button>
        </form>
    @endif
    <h2>ماذا يحدث بعد الإرسال؟</h2>
    <p>تُراجع الأرصدة والتحويلات المعلقة قبل الإغلاق. يشمل الطلب الحساب والبيانات الشخصية المرتبطة به. قد تبقى سجلات المعاملات والتدقيق وأدلة التحقق اللازمة لتسوية نزاع أو منع الاحتيال أو الوفاء بالتزام نظامي. يوضح لك الدعم ما يُحتفظ به وسبب الاحتفاظ عند معالجة الطلب.</p>
    <p>يمكنك أيضًا تقديم الطلب من «حسابي» داخل التطبيق والحصول على رقم متابعة. <a href="{{ route('site.privacy') }}">سياسة الخصوصية</a></p>
</div></section>
@endsection
