@extends('emails.layouts.base', ['organization' => $user->organization])

@section('content')
    <h1 style="margin:0 0 16px;color:#183441;font-size:20px;font-weight:600;">Bună, {{ $user->first_name }}!</h1>

    @if($isNewAccount)
        <p style="margin:0 0 16px;">Contul tău a fost creat. Pentru a-l putea folosi, trebuie să îți setezi o parolă accesând linkul de mai jos:</p>
    @else
        <p style="margin:0 0 16px;">Am primit o cerere de resetare a parolei pentru contul tău. Poți seta o parolă nouă accesând linkul de mai jos:</p>
    @endif

    @include('emails.partials.button', ['url' => $link, 'label' => $isNewAccount ? 'Setează-ți parola' : 'Resetează parola'])

    <p style="margin:0 0 8px;font-size:13px;color:#607d8b;">Dacă butonul de mai sus nu funcționează, copiază acest link în browser:</p>
    <p style="margin:0 0 16px;font-size:13px;word-break:break-all;"><a href="{{ $link }}" style="color:#237c68;">{{ $link }}</a></p>

    @unless($isNewAccount)
        <p style="margin:0 0 16px;">Dacă nu ai solicitat această resetare, poți ignora acest email.</p>
    @endunless

    <p style="margin:0;font-size:13px;color:#607d8b;">Acest link este valabil o perioadă limitată de timp.</p>
@endsection
