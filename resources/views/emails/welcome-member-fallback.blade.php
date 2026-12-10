@extends('emails.layouts.custom')

@section('title', 'Willkommen bei ' . $gym->name)

@section('content')
    <h1 style="margin-top: 0; color: #2d3748; font-size: 19px; font-weight: bold;">
        Willkommen bei {{ $gym->name }}!
    </h1>

    <p style="color: #718096; font-size: 16px; line-height: 1.5em;">
        Hallo {{ $member->first_name }},
    </p>

    <p style="color: #718096; font-size: 16px; line-height: 1.5em;">
        herzlich willkommen bei <strong style="color: #2d3748;">{{ $gym->name }}</strong>! Wir freuen uns sehr, dich als neues Mitglied in unserer Community begr&uuml;&szlig;en zu d&uuml;rfen.
    </p>

    <h2 style="color: #2d3748; font-size: 16px; font-weight: bold;">
        Deine Mitgliedschaft ist ab sofort aktiv
    </h2>

    <p style="color: #718096; font-size: 16px; line-height: 1.5em;">
        Deine Online-Anmeldung wurde erfolgreich verarbeitet. Du kannst ab heute unser Fitnessstudio nutzen!
    </p>

    <p style="color: #718096; font-size: 16px; line-height: 1.5em;">
        <strong style="color: #2d3748;">Zugang zum Studio:</strong> Den Zugang erh&auml;ltst du ganz einfach &uuml;ber den QR-Code in deinem pers&ouml;nlichen Mitgliederbereich.
    </p>

    <h2 style="color: #2d3748; font-size: 16px; font-weight: bold;">
        Dein Mitgliederbereich
    </h2>

    <p style="color: #718096; font-size: 16px; line-height: 1.5em;">
        Logge dich jetzt in deinen pers&ouml;nlichen Mitgliederbereich ein:
    </p>

    {{-- CTA Button --}}
    <table class="body-action" width="100%" cellpadding="0" cellspacing="0" role="presentation" style="margin: 30px auto; text-align: center;">
        <tr>
            <td align="center">
                <table cellpadding="0" cellspacing="0" role="presentation">
                    <tr>
                        <td>
                            <a href="{{ config('app.pwa_url') }}/{{ $gym->slug }}" class="button button--primary" style="display: inline-block; color: #ffffff; text-decoration: none; border-radius: 3px; background-color: #3490dc; border-top: 10px solid #3490dc; border-right: 18px solid #3490dc; border-bottom: 10px solid #3490dc; border-left: 18px solid #3490dc;">
                                Zum Mitgliederbereich
                            </a>
                        </td>
                    </tr>
                </table>
            </td>
        </tr>
    </table>

    <p style="color: #718096; font-size: 16px; line-height: 1.5em;">Hier findest du:</p>

    <table cellpadding="0" cellspacing="0" role="presentation" style="margin: 0 0 20px;">
        <tr><td style="padding: 2px 8px 2px 0; color: #718096; font-size: 15px;" valign="top">&bull;</td><td style="padding: 2px 0; color: #718096; font-size: 15px;">Deinen pers&ouml;nlichen QR-Code f&uuml;r den Studiozugang</td></tr>
        <tr><td style="padding: 2px 8px 2px 0; color: #718096; font-size: 15px;" valign="top">&bull;</td><td style="padding: 2px 0; color: #718096; font-size: 15px;">Deine Vertrags- und Rechnungsdaten</td></tr>
        <tr><td style="padding: 2px 8px 2px 0; color: #718096; font-size: 15px;" valign="top">&bull;</td><td style="padding: 2px 0; color: #718096; font-size: 15px;">Buchungsm&ouml;glichkeiten f&uuml;r Kurse</td></tr>
        <tr><td style="padding: 2px 8px 2px 0; color: #718096; font-size: 15px;" valign="top">&bull;</td><td style="padding: 2px 0; color: #718096; font-size: 15px;">Aktuelle Informationen und Updates</td></tr>
    </table>

    @if($gym->phone)
        <p style="color: #718096; font-size: 16px; line-height: 1.5em;">
            Bei Fragen sind wir gerne f&uuml;r dich da. Du erreichst uns telefonisch unter <strong style="color: #2d3748;">{{ $gym->phone }}</strong> oder per E-Mail.
        </p>
    @endif

    <p style="color: #718096; font-size: 16px; line-height: 1.5em;">
        Wir w&uuml;nschen dir viel Erfolg beim Training und freuen uns auf deinen ersten Besuch!
    </p>

    <p style="color: #718096; font-size: 16px; line-height: 1.5em;">
        Sportliche Gr&uuml;&szlig;e<br>
        Dein {{ $gym->name }} Team
    </p>
@endsection
