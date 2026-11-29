@php
    $organization = $organization ?? null;
    $orgName = $organization?->name ?: config('app.name');
    $contact = array_filter([$organization?->address, $organization?->phone, $organization?->email]);
    $web = $organization?->web ?: $organization?->url;
@endphp
<!DOCTYPE html>
<html lang="ro">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="color-scheme" content="light">
    <title>{{ $orgName }}</title>
</head>
<body style="margin:0;padding:0;background:#f5f8f5;font-family:'Segoe UI',Arial,sans-serif;color:#486775;font-size:15px;line-height:1.55;-webkit-font-smoothing:antialiased;">
@isset($preheader)
    <div style="display:none;max-height:0;overflow:hidden;opacity:0;">{{ $preheader }}</div>
@endisset
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="background:#f5f8f5;">
    <tr>
        <td align="center" style="padding:32px 12px;">
            <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="max-width:600px;">
                {{-- Header --}}
                <tr>
                    <td style="background:#172f3b;border-radius:14px 14px 0 0;padding:24px 32px;border-bottom:3px solid #c4a064;">
                        <table role="presentation" cellpadding="0" cellspacing="0" border="0">
                            <tr>
                                <td style="width:40px;height:40px;background:#237c68;border-radius:10px;text-align:center;vertical-align:middle;color:#ffffff;font-size:18px;font-weight:600;">
                                    {{ mb_strtoupper(mb_substr($orgName, 0, 1)) }}
                                </td>
                                <td style="padding-left:14px;color:#ffffff;font-size:18px;font-weight:600;letter-spacing:0.2px;">
                                    {{ $orgName }}
                                </td>
                            </tr>
                        </table>
                    </td>
                </tr>
                {{-- Content --}}
                <tr>
                    <td style="background:#ffffff;padding:32px;border-left:1px solid #dce5df;border-right:1px solid #dce5df;">
                        @yield('content')
                    </td>
                </tr>
                {{-- Footer --}}
                <tr>
                    <td style="background:#edf2ee;border:1px solid #dce5df;border-top:0;border-radius:0 0 14px 14px;padding:20px 32px;font-size:12px;line-height:1.6;color:#607d8b;">
                        <div style="color:#183441;font-weight:600;font-size:13px;">{{ $orgName }}</div>
                        @if($contact)
                            <div>{{ implode(' · ', $contact) }}</div>
                        @endif
                        @if($web)
                            <div><a href="{{ str_starts_with($web, 'http') ? $web : 'https://'.$web }}" style="color:#237c68;text-decoration:none;">{{ preg_replace('~^https?://~', '', rtrim($web, '/')) }}</a></div>
                        @endif
                        <div style="margin-top:12px;color:#7b9eaa;">
                            Acest mesaj a fost trimis automat, te rugăm să nu răspunzi la el.<br>
                            &copy; {{ now()->year }} {{ $orgName }}
                        </div>
                    </td>
                </tr>
            </table>
        </td>
    </tr>
</table>
</body>
</html>
