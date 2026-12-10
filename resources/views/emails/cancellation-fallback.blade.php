@extends('emails.layouts.custom')

@section('title', 'Kündigungsbestätigung - ' . $gym->name)

@section('content')
    <h1 style="margin-top: 0; color: #2d3748; font-size: 19px; font-weight: bold;">
        K&uuml;ndigungsbest&auml;tigung
    </h1>

    <p style="color: #718096; font-size: 16px; line-height: 1.5em;">
        Hallo {{ $member->first_name }},
    </p>

    <p style="color: #718096; font-size: 16px; line-height: 1.5em;">
        wir best&auml;tigen hiermit den Erhalt deiner K&uuml;ndigung.
    </p>

    <p style="color: #718096; font-size: 16px; line-height: 1.5em;">
        <strong style="color: #2d3748;">Deine K&uuml;ndigung im &Uuml;berblick:</strong><br>
        @if ($membership->cancellation_received_at)
            Eingegangen am: {{ $membership->cancellation_received_at->format('d.m.Y, H:i') }} Uhr<br>
        @endif
        Vertrag: {{ $membership->membershipPlan?->name }} (Vertragsnummer {{ $membership->id }})<br>
        @if ($membership->cancellation_reason)
            K&uuml;ndigungsgrund: {{ $membership->cancellation_reason }}<br>
        @endif
        Beendigungszeitpunkt: {{ $membership->cancellation_date->format('d.m.Y') }}
    </p>

    <p style="color: #718096; font-size: 16px; line-height: 1.5em;">
        Deine Mitgliedschaft endet zum <strong style="color: #2d3748;">{{ $membership->cancellation_date->format('d.m.Y') }}</strong>.
    </p>

    <p style="color: #718096; font-size: 16px; line-height: 1.5em;">
        Bis zu diesem Datum kannst du selbstverst&auml;ndlich weiterhin alle Einrichtungen nutzen.
    </p>

    <p style="color: #718096; font-size: 16px; line-height: 1.5em;">
        Wir bedauern deine Entscheidung und w&uuml;rden uns freuen, dich vielleicht in Zukunft wieder bei uns begr&uuml;&szlig;en zu d&uuml;rfen.
    </p>

    <p style="color: #718096; font-size: 16px; line-height: 1.5em;">
        Sportliche Gr&uuml;&szlig;e<br>
        Dein {{ $gym->name }} Team
    </p>
@endsection
