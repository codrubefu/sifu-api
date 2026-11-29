@extends('emails.layouts.base')

@section('content')
    <div style="color:#486775;font-size:15px;">
        {{ \App\Notifications\Mail\EmailFormatter::bodyToHtml($body) }}
    </div>
    @if(!empty($actionUrl))
        @include('emails.partials.button', ['url' => $actionUrl, 'label' => $actionLabel ?? 'Deschide'])
    @endif
@endsection
