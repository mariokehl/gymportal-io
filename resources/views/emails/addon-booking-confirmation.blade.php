@extends('emails.layouts.custom')

@section('title', 'Buchungsbestätigung - ' . $gym->name)

@section('content')
    <h1 style="margin-top: 0; color: #2d3748; font-size: 19px; font-weight: bold;">
        Buchungsbestätigung
    </h1>

    <p style="color: #718096; font-size: 16px; line-height: 1.5em;">
        Hallo {{ $member->first_name }},
    </p>

    <p style="color: #718096; font-size: 16px; line-height: 1.5em;">
        du hast über die App eine Zusatzleistung gebucht. Hiermit bestätigen wir dir die Buchung.
    </p>

    <table width="100%" cellpadding="0" cellspacing="0" role="presentation" style="margin: 15px 0 25px;">
        <tr>
            <td style="padding: 10px; border-bottom: 1px solid #edeff2; font-weight: bold; width: 40%; color: #b0adc5; font-size: 14px;">Leistung</td>
            <td style="padding: 10px; border-bottom: 1px solid #edeff2; color: #718096; font-size: 14px;">{{ $addon->name }}@if ($addon->description)<br>{{ $addon->description }}@endif</td>
        </tr>
        <tr>
            <td style="padding: 10px; border-bottom: 1px solid #edeff2; font-weight: bold; width: 40%; color: #b0adc5; font-size: 14px;">Vertrag</td>
            <td style="padding: 10px; border-bottom: 1px solid #edeff2; color: #718096; font-size: 14px;">{{ $membership->membershipPlan?->name }} (Vertragsnummer {{ $membership->id }})</td>
        </tr>
        <tr>
            <td style="padding: 10px; border-bottom: 1px solid #edeff2; font-weight: bold; width: 40%; color: #b0adc5; font-size: 14px;">Gebucht am</td>
            <td style="padding: 10px; border-bottom: 1px solid #edeff2; color: #718096; font-size: 14px;">{{ $bookedAt->format('d.m.Y, H:i') }} Uhr</td>
        </tr>
        <tr>
            <td style="padding: 10px; border-bottom: 1px solid #edeff2; font-weight: bold; width: 40%; color: #b0adc5; font-size: 14px;">Preis</td>
            <td style="padding: 10px; border-bottom: 1px solid #edeff2; color: #718096; font-size: 14px;">{{ number_format($quote['price'], 2, ',', '.') }} € pro Monat (inkl. Umsatzsteuer)</td>
        </tr>
        @if ($quote['trial_granted'])
            <tr>
                <td style="padding: 10px; border-bottom: 1px solid #edeff2; font-weight: bold; width: 40%; color: #b0adc5; font-size: 14px;">Gratis bis</td>
                <td style="padding: 10px; border-bottom: 1px solid #edeff2; color: #718096; font-size: 14px;">{{ \Carbon\Carbon::parse($quote['trial_ends_at'])->format('d.m.Y') }}</td>
            </tr>
        @elseif ($quote['due_now'] > 0)
            <tr>
                <td style="padding: 10px; border-bottom: 1px solid #edeff2; font-weight: bold; width: 40%; color: #b0adc5; font-size: 14px;">Heute fällig</td>
                <td style="padding: 10px; border-bottom: 1px solid #edeff2; color: #718096; font-size: 14px;">{{ number_format($quote['due_now'], 2, ',', '.') }} € (Zeitraum bis {{ \Carbon\Carbon::parse($quote['due_now_until'])->format('d.m.Y') }})</td>
            </tr>
        @endif
        <tr>
            <td style="padding: 10px; border-bottom: 1px solid #edeff2; font-weight: bold; width: 40%; color: #b0adc5; font-size: 14px;">{{ $quote['trial_granted'] ? 'Erste Abbuchung zum' : 'Nächste Abbuchung zum' }}</td>
            <td style="padding: 10px; border-bottom: 1px solid #edeff2; color: #718096; font-size: 14px;">{{ \Carbon\Carbon::parse($quote['first_billing_date'])->format('d.m.Y') }}, danach monatlich</td>
        </tr>
        <tr>
            <td style="padding: 10px; border-bottom: 1px solid #edeff2; font-weight: bold; width: 40%; color: #b0adc5; font-size: 14px;">Zahlungsart</td>
            <td style="padding: 10px; border-bottom: 1px solid #edeff2; color: #718096; font-size: 14px;">{{ $paymentAccount ? 'SEPA-Lastschrift von '.$paymentAccount : 'SEPA-Lastschrift' }}</td>
        </tr>
        <tr>
            <td style="padding: 10px; border-bottom: 1px solid #edeff2; font-weight: bold; width: 40%; color: #b0adc5; font-size: 14px;">Laufzeit</td>
            <td style="padding: 10px; border-bottom: 1px solid #edeff2; color: #718096; font-size: 14px;">Unbefristet, monatlich in der App kündbar</td>
        </tr>
    </table>

    @if ($termsUrl || $withdrawalUrl)
        <p style="color: #718096; font-size: 16px; line-height: 1.5em;">
            @if ($termsUrl)
                Es gelten unsere <a href="{{ $termsUrl }}" style="color: #3490dc;">Allgemeinen Geschäftsbedingungen</a>.
            @endif
            @if ($withdrawalUrl)
                Hinweise zu deinem Widerrufsrecht findest du in der <a href="{{ $withdrawalUrl }}" style="color: #3490dc;">Widerrufsbelehrung</a>.
            @endif
        </p>
    @endif

    <p style="color: #718096; font-size: 16px; line-height: 1.5em;">
        Sportliche Grüße<br>
        Dein {{ $gym->name }} Team
    </p>
@endsection
