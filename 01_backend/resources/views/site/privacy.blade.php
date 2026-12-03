@extends('site.layout')
@section('title', 'سياسة خصوصية أميال باي')
@section('body')
<section class="section"><div class="wrap prose">
    {!! \Illuminate\Support\Str::markdown(file_get_contents(resource_path('legal/ar/privacy.md')), ['html_input' => 'strip', 'allow_unsafe_links' => false]) !!}
    <p><a href="{{ route('site.delete-account') }}">طلب حذف الحساب والبيانات</a></p>
</div></section>
@endsection
