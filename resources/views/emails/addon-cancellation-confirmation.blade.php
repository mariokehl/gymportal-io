@extends('emails.layouts.custom')

@section('title', 'Kündigungsbestätigung - ' . $gym->name)

@section('content')
    <h1 style="margin-top: 0; color: #2d3748; font-size: 19px; font-weight: bold;">
        Kündigungsbestätigung
    </h1>

    <p style="color: #718096; font-size: 16px; line-height: 1.5em;">
        Hallo {{ $member->first_name }},
    </p>

    <p style="color: #718096; font-size: 16px; line-height: 1.5em;">
        wir bestätigen dir den Eingang deiner Kündigung über die App.
    </p>

    <table width="100%" cellpadding="0" cellspacing="0" role="presentation" style="margin: 15px 0 25px;">
        <tr>
            <td style="padding: 10px; border-bottom: 1px solid #edeff2; font-weight: bold; width: 40%; color: #b0adc5; font-size: 14px;">Gekündigte Leistung</td>
            <td style="padding: 10px; border-bottom: 1px solid #edeff2; color: #718096; font-size: 14px;">{{ $addon->name }}</td>
        </tr>
        <tr>
            <td style="padding: 10px; border-bottom: 1px solid #edeff2; font-weight: bold; width: 40%; color: #b0adc5; font-size: 14px;">Vertrag</td>
            <td style="padding: 10px; border-bottom: 1px solid #edeff2; color: #718096; font-size: 14px;">{{ $membership->membershipPlan?->name }} (Vertragsnummer {{ $membership->id }})</td>
        </tr>
        <tr>
            <td style="padding: 10px; border-bottom: 1px solid #edeff2; font-weight: bold; width: 40%; color: #b0adc5; font-size: 14px;">Eingegangen am</td>
            <td style="padding: 10px; border-bottom: 1px solid #edeff2; color: #718096; font-size: 14px;">{{ $receivedAt->format('d.m.Y, H:i') }} Uhr</td>
        </tr>
        <tr>
            <td style="padding: 10px; border-bottom: 1px solid #edeff2; font-weight: bold; width: 40%; color: #b0adc5; font-size: 14px;">Endet am</td>
            <td style="padding: 10px; border-bottom: 1px solid #edeff2; color: #718096; font-size: 14px;">{{ $effectiveAt->format('d.m.Y') }}</td>
        </tr>
    </table>

    <p style="color: #718096; font-size: 16px; line-height: 1.5em;">
        Bis dahin kannst du die Leistung weiter nutzen. Für die Zeit danach wird sie nicht mehr berechnet. Deine Mitgliedschaft bleibt von dieser Kündigung unberührt.
    </p>

    <p style="color: #718096; font-size: 16px; line-height: 1.5em;">
        Sportliche Grüße<br>
        Dein {{ $gym->name }} Team
    </p>
@endsection
