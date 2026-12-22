@extends('emails.layouts.custom')

@section('title', 'Bestätigung deiner Vertragspause - ' . $gym->name)

@section('content')
    <h1 style="margin-top: 0; color: #2d3748; font-size: 19px; font-weight: bold;">
        Best&auml;tigung deiner Vertragspause
    </h1>

    <p style="color: #718096; font-size: 16px; line-height: 1.5em;">
        Hallo {{ $member->first_name }},
    </p>

    <p style="color: #718096; font-size: 16px; line-height: 1.5em;">
        wir haben eine Pause f&uuml;r deinen Vertrag eingetragen.
    </p>

    <p style="color: #718096; font-size: 16px; line-height: 1.5em;">
        <strong style="color: #2d3748;">Deine Pause im &Uuml;berblick:</strong><br>
        Vertrag: {{ $membership->membershipPlan?->name }} (Vertragsnummer {{ $membership->id }})<br>
        Pause vom {{ $membership->pause_start_date?->format('d.m.Y') }} bis {{ $membership->pause_end_date?->format('d.m.Y') }}<br>
        @if ($membership->end_date)
            Neues Vertragsende: {{ $membership->end_date->format('d.m.Y') }}
        @endif
    </p>

    <p style="color: #718096; font-size: 16px; line-height: 1.5em;">
        Wenn du diese Pause nicht veranlasst hast, melde dich bitte bei uns, indem du auf diese E-Mail antwortest.
    </p>

    <p style="color: #718096; font-size: 16px; line-height: 1.5em;">
        Sportliche Gr&uuml;&szlig;e<br>
        Dein {{ $gym->name }} Team
    </p>
@endsection
