@extends('site.layout')
@section('title', 'شروط استخدام أميال باي')
@section('body')
<section class="section"><div class="wrap prose">
    @include('site._terms-content')
    <p><a href="{{ route('site.delete-account') }}">طلب حذف الحساب والبيانات</a></p>
</div></section>
@endsection
