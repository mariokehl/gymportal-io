<?php

namespace App\Services;

use App\Models\EmailTemplate;
use App\Models\Gym;
use App\Models\Member;
use App\Models\Membership;

class EmailTemplateService
{
    /**
     * Get the appropriate template for a specific type and gym.
     */
    public function getTemplate(Gym $gym, string $type): ?EmailTemplate
    {
        // First try to get the default template for this type
        $template = EmailTemplate::forGym($gym->id)
            ->ofType($type)
            ->default()
            ->active()
            ->first();

        // If no default found, get any active template of this type
        if (! $template) {
            $template = EmailTemplate::forGym($gym->id)
                ->ofType($type)
                ->active()
                ->first();
        }

        return $template;
    }

    /**
     * Render a template with member and gym data.
     */
    public function renderTemplate(
        EmailTemplate $template,
        Gym $gym,
        ?Member $member = null,
        array $additionalData = []
    ): array {
        $placeholderData = $this->buildPlaceholderData($gym, $member, $additionalData);

        return $template->replacePlaceholders($placeholderData);
    }

    /**
     * Get template and render it in one step.
     */
    public function getAndRenderTemplate(
        Gym $gym,
        string $type,
        ?Member $member = null,
        array $additionalData = []
    ): ?array {
        $template = $this->getTemplate($gym, $type);

        if (! $template) {
            return null;
        }

        return $this->renderTemplate($template, $gym, $member, $additionalData);
    }

    /**
     * Get template definitions for frontend template creation.
     */
    public function getTemplateDefinitions(): array
    {
        $definitions = [
            'welcome' => [
                'name' => 'Willkommens-E-Mail',
                'subject' => 'Herzlich willkommen bei [Fitnessstudio-Name]!',
                'body' => '
                    <p>Hallo [Vorname],</p>

                    <p>herzlich willkommen bei <strong>[Fitnessstudio-Name]</strong>! Wir freuen uns sehr, dich als neues Mitglied in unserer Community begrüßen zu dürfen.</p>

                    <h2>Deine Mitgliedschaft ist ab sofort aktiv</h2>
                    <p>Deine Online-Anmeldung wurde erfolgreich verarbeitet. Du kannst ab heute unser Fitnessstudio nutzen!</p>

                    <p><strong>Zugang zum Studio:</strong> Den Zugang erhältst du ganz einfach über den QR-Code in deinem persönlichen Mitgliederbereich.</p>

                    <h2>Dein Mitgliederbereich</h2>
                    <p>Logge dich jetzt in deinen persönlichen Mitgliederbereich ein:<br>
                    <strong><a href="[Mitgliederbereich-Link]">→ Zum Mitgliederbereich</a></strong></p>

                    <p>Hier findest du:</p>
                    <ul>
                        <li>Deinen persönlichen QR-Code für den Studiozugang</li>
                        <li>Deine Vertrags- und Rechnungsdaten</li>
                        <li>Buchungsmöglichkeiten für Kurse</li>
                        <li>Aktuelle Informationen und Updates</li>
                    </ul>

                    <p>Bei Fragen sind wir gerne für dich da. Du erreichst uns telefonisch unter <strong>[Telefon]</strong> oder per E-Mail.</p>

                    <p>Wir wünschen dir viel Erfolg beim Training und freuen uns auf deinen ersten Besuch!</p>

                    <p>Sportliche Grüße<br>
                    Dein [Fitnessstudio-Name] Team</p>
                ',
            ],
            'confirmation' => [
                'name' => 'Bestätigungs-E-Mail',
                'subject' => 'Deine Anmeldung bei [Fitnessstudio-Name] ist bestätigt',
                'body' => '
                    <p>Hallo [Vorname],</p>

                    <p>vielen Dank für deine Anmeldung bei <strong>[Fitnessstudio-Name]</strong>!</p>

                    <p>Deine Mitgliedsdaten:</p>
                    <ul>
                        <li><strong>Mitgliedsnummer:</strong> [Mitgliedsnummer]</li>
                        <li><strong>Startdatum:</strong> [Startdatum]</li>
                        <li><strong>Vertragslaufzeit:</strong> [Vertragslaufzeit]</li>
                        <li><strong>Monatsbeitrag:</strong> [Monatsbeitrag] EUR</li>
                    </ul>

                    <p>Du erhältst in Kürze weitere Informationen zur Nutzung unserer Einrichtungen.</p>

                    <p>Sportliche Grüße<br>
                    Dein [Fitnessstudio-Name] Team</p>
                ',
            ],
            'reminder' => [
                'name' => 'Erinnerungs-E-Mail',
                'subject' => 'Wir vermissen dich - [Fitnessstudio-Name]',
                'body' => '
                    <p>Hallo [Vorname],</p>

                    <p>wir möchten dich daran erinnern, dass wir dich schon lange nicht mehr in unserem Studio gesehen haben.</p>

                    <p>Komm doch wieder vorbei - wir freuen uns auf dich!</p>

                    <p>Öffnungszeiten und weitere Informationen findest du auf unserer Website: <a href="[Website]">[Website]</a></p>

                    <p>Bei Fragen erreichst du uns unter [Telefon].</p>

                    <p>Sportliche Grüße<br>
                    Dein [Fitnessstudio-Name] Team</p>
                ',
            ],
            'cancellation' => [
                'name' => 'Kündigungs-Bestätigung',
                'subject' => 'Bestätigung deiner Kündigung - [Fitnessstudio-Name]',
                'body' => '
                    <p>Hallo [Vorname],</p>

                    <p>wir bestätigen hiermit den Erhalt deiner Kündigung.</p>

                    <p><strong>Deine Kündigung im Überblick:</strong><br>
                    Eingegangen am: [Kuendigungseingang]<br>
                    Vertrag: [Tarif-Name] (Vertragsnummer [Vertragsnummer])<br>
                    Kündigungsgrund: [Kuendigungsgrund]<br>
                    Beendigungszeitpunkt: [Kuendigungstermin]</p>

                    <p>Deine Mitgliedschaft endet zum <strong>[Kuendigungstermin]</strong>.</p>

                    <p>Bis zu diesem Datum kannst du selbstverständlich weiterhin alle Einrichtungen nutzen.</p>

                    <p>Wir bedauern deine Entscheidung und würden uns freuen, dich vielleicht in Zukunft wieder bei uns begrüßen zu dürfen.</p>

                    <p>Sportliche Grüße<br>
                    Dein [Fitnessstudio-Name] Team</p>
                ',
            ],
            'pause' => [
                'name' => 'Pausen-Bestätigung',
                'subject' => 'Bestätigung deiner Vertragspause - [Fitnessstudio-Name]',
                'body' => '
                    <p>Hallo [Vorname],</p>

                    <p>wir haben eine Pause für deinen Vertrag eingetragen.</p>

                    <p><strong>Deine Pause im Überblick:</strong><br>
                    Vertrag: [Tarif-Name] (Vertragsnummer [Vertragsnummer])<br>
                    Pause vom [Pausenbeginn] bis [Pausenende]<br>
                    Neues Vertragsende: [Vertragsende]</p>

                    <p>Wenn du diese Pause nicht veranlasst hast, melde dich bitte bei uns, indem du auf diese E-Mail antwortest.</p>

                    <p>Sportliche Grüße<br>
                    Dein [Fitnessstudio-Name] Team</p>
                ',
            ],
            'invoice' => [
                'name' => 'Rechnungs-E-Mail',
                'subject' => 'Deine Rechnung von [Fitnessstudio-Name]',
                'body' => '
                    <p>Hallo [Vorname],</p>

                    <p>anbei erhältst du deine aktuelle Rechnung über <strong>[Monatsbeitrag] EUR</strong>.</p>

                    <p>Der Betrag wird wie vereinbart von deinem Konto abgebucht.</p>

                    <p>Bei Fragen zur Rechnung sind wir gerne für dich da.</p>

                    <p>Sportliche Grüße<br>
                    Dein [Fitnessstudio-Name] Team</p>

                    <p>Telefon: [Telefon]<br>
                    E-Mail: Antworte einfach auf diese E-Mail</p>
                ',
            ],
            'general' => [
                'name' => 'Allgemeine E-Mail',
                'subject' => 'Information von [Fitnessstudio-Name]',
                'body' => '
                    <p>Hallo [Vorname],</p>

                    <p>wir möchten dich über Neuigkeiten in unserem Fitnessstudio informieren.</p>

                    <p>[Hier können Sie Ihren individuellen Inhalt einfügen]</p>

                    <p>Bei Fragen sind wir gerne für dich da.</p>

                    <p>Sportliche Grüße<br>
                    Dein [Fitnessstudio-Name] Team</p>

                    <p>Kontakt:<br>
                    Telefon: [Telefon]<br>
                    Website: [Website]</p>
                ',
            ],
            'payment_failed' => [
                'name' => 'Zahlung fehlgeschlagen',
                'subject' => 'Wichtig: Deine Zahlung konnte nicht verarbeitet werden - [Fitnessstudio-Name]',
                'body' => '
                    <p>Hallo [Vorname],</p>

                    <p>leider konnten wir deine letzte Zahlung nicht erfolgreich verarbeiten.</p>

                    <h2 style="color: #dc3545;">Wichtiger Hinweis: Zugang vorübergehend gesperrt</h2>
                    <p>Aufgrund der fehlgeschlagenen Zahlung wurde dein Zugang zu <strong>[Fitnessstudio-Name]</strong> vorübergehend gesperrt. Du kannst unsere Einrichtungen derzeit nicht nutzen.</p>

                    <h3>Was ist passiert?</h3>
                    <p>Die automatische Abbuchung deines Mitgliedsbeitrags konnte nicht durchgeführt werden. Dies kann verschiedene Gründe haben:</p>
                    <ul>
                        <li>Unzureichende Deckung auf deinem Konto</li>
                        <li>Abgelaufene oder gesperrte Zahlungsmethode</li>
                        <li>Technische Probleme bei der Zahlungsabwicklung</li>
                    </ul>

                    <h3>Was musst du tun?</h3>
                    <p>Um deinen Zugang wiederherzustellen, bitten wir dich:</p>
                    <ol>
                        <li>Überprüfe deine hinterlegte Zahlungsmethode</li>
                        <li>Stelle sicher, dass ausreichend Guthaben verfügbar ist</li>
                        <li>Logge dich in deinen Mitgliederbereich ein, um die Zahlung zu aktualisieren</li>
                    </ol>

                    <p style="text-align: center;"><strong><a href="[Mitgliederbereich-Link]">→ Zum Mitgliederbereich</a></strong></p>

                    <p>Alternativ kannst du deine offene Zahlung direkt über folgenden Link begleichen:<br>
                    <strong><a href="[Mollie-Zahlungslink]">→ Jetzt bezahlen</a></strong></p>

                    <p><strong>Brauchst du Hilfe?</strong><br>
                    Unser Team ist gerne für dich da. Kontaktiere uns unter <strong>[Telefon]</strong>.</p>

                    <p>Sobald die Zahlung erfolgreich verarbeitet wurde, wird dein Zugang automatisch wieder freigeschaltet.</p>

                    <p>Sportliche Grüße<br>
                    Dein [Fitnessstudio-Name] Team</p>
                ',
            ],
            'dunning_level_1' => [
                'name' => 'Zahlungserinnerung',
                'subject' => 'Zahlungserinnerung - [Fitnessstudio-Name]',
                'body' => '
                    <p>Hallo [Vorname],</p>

                    <p>sicher ist es dir entgangen: Für deine Mitgliedschaft bei <strong>[Fitnessstudio-Name]</strong> ist noch ein Betrag offen.</p>

                    <ul>
                        <li><strong>Offener Betrag:</strong> [Offener-Betrag] EUR</li>
                        <li><strong>Fällig seit:</strong> [Faelligkeitsdatum]</li>
                    </ul>

                    <p>Bitte gleiche den Betrag bis zum <strong>[Zahlungsfrist]</strong> aus. Falls sich die Zahlung bereits überschnitten hat, betrachte diese E-Mail bitte als gegenstandslos.</p>

                    <p>Deine Zahlungsdaten kannst du jederzeit in deinem Mitgliederbereich prüfen:<br>
                    <strong><a href="[Mitgliederbereich-Link]">→ Zum Mitgliederbereich</a></strong></p>

                    <p>Bei Fragen erreichst du uns unter <strong>[Telefon]</strong>.</p>

                    <p>Sportliche Grüße<br>
                    Dein [Fitnessstudio-Name] Team</p>
                ',
            ],
            'dunning_level_2' => [
                'name' => '1. Mahnung',
                'subject' => '1. Mahnung - [Fitnessstudio-Name]',
                'body' => '
                    <p>Hallo [Vorname],</p>

                    <p>trotz unserer Zahlungserinnerung konnten wir bisher keinen Zahlungseingang feststellen. Wir mahnen den offenen Betrag hiermit an.</p>

                    <ul>
                        <li><strong>Offener Betrag:</strong> [Offener-Betrag] EUR</li>
                        <li><strong>Mahngebühr:</strong> [Mahngebuehr] EUR</li>
                        <li><strong>Gesamtbetrag:</strong> [Gesamtbetrag] EUR</li>
                        <li><strong>Fällig seit:</strong> [Faelligkeitsdatum]</li>
                    </ul>

                    <p>Bitte begleiche den Gesamtbetrag bis zum <strong>[Zahlungsfrist]</strong>.</p>

                    <p><strong><a href="[Mitgliederbereich-Link]">→ Zum Mitgliederbereich</a></strong></p>

                    <p>Wenn du Fragen zu dieser Mahnung hast oder eine Ratenzahlung wünschst, sprich uns bitte an: <strong>[Telefon]</strong>.</p>

                    <p>Sportliche Grüße<br>
                    Dein [Fitnessstudio-Name] Team</p>
                ',
            ],
            'dunning_level_3' => [
                'name' => '2. Mahnung',
                'subject' => '2. Mahnung - letzte Aufforderung - [Fitnessstudio-Name]',
                'body' => '
                    <p>Hallo [Vorname],</p>

                    <p>leider ist der offene Betrag trotz Erinnerung und Mahnung weiterhin nicht ausgeglichen. Wir fordern dich hiermit letztmalig zur Zahlung auf.</p>

                    <ul>
                        <li><strong>Offener Betrag:</strong> [Offener-Betrag] EUR</li>
                        <li><strong>Mahngebühr:</strong> [Mahngebuehr] EUR</li>
                        <li><strong>Gesamtbetrag:</strong> [Gesamtbetrag] EUR</li>
                        <li><strong>Fällig seit:</strong> [Faelligkeitsdatum]</li>
                    </ul>

                    <p><strong>Bitte zahle den Gesamtbetrag bis zum [Zahlungsfrist].</strong></p>

                    <p>Geht bis dahin keine Zahlung ein, müssen wir die Forderung an unseren Inkassopartner übergeben. Dadurch entstehen weitere Kosten, die du tragen musst.</p>

                    <p><strong><a href="[Mitgliederbereich-Link]">→ Zum Mitgliederbereich</a></strong></p>

                    <p>Falls du die Forderung für unberechtigt hältst oder eine Zahlungsvereinbarung treffen möchtest, melde dich bitte umgehend unter <strong>[Telefon]</strong>.</p>

                    <p>Sportliche Grüße<br>
                    Dein [Fitnessstudio-Name] Team</p>
                ',
            ],
            'login_code' => [
                'name' => 'Anmeldecode',
                'subject' => 'Dein Anmeldecode für [Fitnessstudio-Name]',
                'body' => '
                    <p>Hallo [Vorname],</p>

                    <p>Du hast einen Anmeldecode für den Zugang zum [Fitnessstudio-Name] Mitglieder-Portal angefordert.</p>

                    <table width="100%" cellpadding="0" cellspacing="0" role="presentation" style="margin: 30px 0;">
                        <tr>
                            <td align="center">
                                <table cellpadding="0" cellspacing="0" role="presentation" style="border: 2px dashed #3490dc; border-radius: 5px;">
                                    <tr>
                                        <td style="padding: 20px 40px; text-align: center;">
                                            <p style="margin: 0; font-size: 36px; font-weight: 900; color: #3490dc; letter-spacing: 8px; font-family: \'Courier New\', Monaco, monospace;">[Anmeldecode]</p>
                                        </td>
                                    </tr>
                                </table>
                            </td>
                        </tr>
                    </table>

                    <table width="100%" cellpadding="0" cellspacing="0" role="presentation" style="margin: 25px 0;">
                        <tr>
                            <td style="padding: 15px 20px; background-color: #f8fafc; border-left: 4px solid #3490dc;">
                                <p style="margin: 0 0 10px; color: #2d3748; font-size: 14px; font-weight: bold;">So meldest du dich an:</p>
                                <table cellpadding="0" cellspacing="0" role="presentation">
                                    <tr><td style="padding: 3px 0; color: #718096; font-size: 14px;" valign="top">1.&nbsp;&nbsp;</td><td style="padding: 3px 0; color: #718096; font-size: 14px;">Öffne die Mitglieder-App oder Website</td></tr>
                                    <tr><td style="padding: 3px 0; color: #718096; font-size: 14px;" valign="top">2.&nbsp;&nbsp;</td><td style="padding: 3px 0; color: #718096; font-size: 14px;">Gib diesen 6-stelligen Code ein</td></tr>
                                    <tr><td style="padding: 3px 0; color: #718096; font-size: 14px;" valign="top">3.&nbsp;&nbsp;</td><td style="padding: 3px 0; color: #718096; font-size: 14px;">Klicke auf &quot;Anmelden&quot;</td></tr>
                                </table>
                            </td>
                        </tr>
                    </table>

                    <table width="100%" cellpadding="0" cellspacing="0" role="presentation" style="margin: 25px 0;">
                        <tr>
                            <td style="padding: 15px 20px; background-color: #fffff0; border: 1px solid #fefcbf; border-radius: 5px;">
                                <p style="margin: 0 0 8px; color: #975a16; font-size: 14px; font-weight: bold;">Sicherheitshinweise</p>
                                <table cellpadding="0" cellspacing="0" role="presentation">
                                    <tr><td style="padding: 2px 8px 2px 0; color: #975a16; font-size: 13px;" valign="top">&bull;</td><td style="padding: 2px 0; color: #975a16; font-size: 13px;">Dieser Code ist nur <strong>wenige Minuten</strong> gültig</td></tr>
                                    <tr><td style="padding: 2px 8px 2px 0; color: #975a16; font-size: 13px;" valign="top">&bull;</td><td style="padding: 2px 0; color: #975a16; font-size: 13px;">Der Code kann nur <strong>einmal</strong> verwendet werden</td></tr>
                                    <tr><td style="padding: 2px 8px 2px 0; color: #975a16; font-size: 13px;" valign="top">&bull;</td><td style="padding: 2px 0; color: #975a16; font-size: 13px;">Teile den Code <strong>niemals</strong> mit anderen</td></tr>
                                </table>
                            </td>
                        </tr>
                    </table>

                    <p style="color: #718096; font-size: 14px; line-height: 1.5em;">Falls du diesen Code nicht angefordert hast, ignoriere diese E-Mail einfach.</p>

                    <p>Sportliche Grüße<br>
                    Dein [Fitnessstudio-Name] Team</p>
                ',
            ],
            'member_app_access' => [
                'name' => 'App-Zugangslink',
                'subject' => 'Zugang zur [Fitnessstudio-Name] Mitglieder-App',
                'body' => '
                    <p>Hallo [Vorname],</p>

                    <p>Du hast einen Zugangslink zur Mitglieder-App angefordert. Mit diesem Link kannst du dich direkt in der App anmelden und auf alle deine Mitgliederfunktionen zugreifen.</p>

                    <table width="100%" cellpadding="0" cellspacing="0" role="presentation" style="margin: 30px auto; text-align: center;">
                        <tr>
                            <td align="center">
                                <table cellpadding="0" cellspacing="0" role="presentation">
                                    <tr>
                                        <td>
                                            <a href="[Mitgliederbereich-Link]" style="display: inline-block; color: #ffffff; text-decoration: none; border-radius: 3px; background-color: #3490dc; border-top: 10px solid #3490dc; border-right: 18px solid #3490dc; border-bottom: 10px solid #3490dc; border-left: 18px solid #3490dc;">Zur Mitglieder-App</a>
                                        </td>
                                    </tr>
                                </table>
                            </td>
                        </tr>
                    </table>

                    <p>Falls der Button nicht funktioniert, kannst du diesen Link kopieren:</p>
                    <p style="color: #718096; font-size: 13px; line-height: 1.5em; background-color: #f8fafc; padding: 8px 12px; border-radius: 3px; word-break: break-all;">[Mitgliederbereich-Link]</p>

                    <table width="100%" cellpadding="0" cellspacing="0" role="presentation" style="margin: 25px 0;">
                        <tr>
                            <td style="padding: 15px 20px; background-color: #f8fafc; border-left: 4px solid #3490dc;">
                                <p style="margin: 0 0 10px; color: #2d3748; font-size: 14px; font-weight: bold;">Was du in der App kannst:</p>
                                <table cellpadding="0" cellspacing="0" role="presentation">
                                    <tr><td style="padding: 2px 8px 2px 0; color: #718096; font-size: 14px;" valign="top">&bull;</td><td style="padding: 2px 0; color: #718096; font-size: 14px;">QR-Code für den Gym-Zugang anzeigen</td></tr>
                                    <tr><td style="padding: 2px 8px 2px 0; color: #718096; font-size: 14px;" valign="top">&bull;</td><td style="padding: 2px 0; color: #718096; font-size: 14px;">Deine Mitgliedschaft verwalten</td></tr>
                                    <tr><td style="padding: 2px 8px 2px 0; color: #718096; font-size: 14px;" valign="top">&bull;</td><td style="padding: 2px 0; color: #718096; font-size: 14px;">Check-in Historie einsehen</td></tr>
                                    <tr><td style="padding: 2px 8px 2px 0; color: #718096; font-size: 14px;" valign="top">&bull;</td><td style="padding: 2px 0; color: #718096; font-size: 14px;">Kontaktdaten aktualisieren</td></tr>
                                    <tr><td style="padding: 2px 8px 2px 0; color: #718096; font-size: 14px;" valign="top">&bull;</td><td style="padding: 2px 0; color: #718096; font-size: 14px;">Zusätzliche Services nutzen</td></tr>
                                </table>
                            </td>
                        </tr>
                    </table>

                    <h2>App installieren (PWA)</h2>

                    <p>Die Mitglieder-App kann als Progressive Web App (PWA) auf deinem Smartphone installiert werden:</p>

                    <h3>iOS (iPhone/iPad):</h3>
                    <ol style="padding-left: 0; margin-left: 0; list-style-position: inside;">
                        <li>Öffne den Link in Safari</li>
                        <li>Tippe auf das Teilen-Symbol</li>
                        <li>Wähle &quot;Zum Home-Bildschirm&quot;</li>
                        <li>Tippe auf &quot;Hinzufügen&quot;</li>
                    </ol>

                    <h3>Android:</h3>
                    <ol style="padding-left: 0; margin-left: 0; list-style-position: inside;">
                        <li>Öffne den Link in Chrome</li>
                        <li>Tippe auf das Menü (3 Punkte)</li>
                        <li>Wähle &quot;App installieren&quot; oder &quot;Zum Startbildschirm hinzufügen&quot;</li>
                        <li>Folge den Anweisungen</li>
                    </ol>

                    <p>Sportliche Grüße<br>
                    Dein [Fitnessstudio-Name] Team</p>
                ',
            ],
        ];

        // Remove PHP source code indentation from body strings
        foreach ($definitions as &$definition) {
            $definition['body'] = $this->dedentHtml($definition['body']);
        }

        return $definitions;
    }

    /**
     * Remove common leading whitespace from a multi-line HTML string.
     */
    private function dedentHtml(string $html): string
    {
        $html = trim($html, "\n");
        $lines = explode("\n", $html);

        // Find minimum indentation (ignoring empty lines)
        $minIndent = PHP_INT_MAX;
        foreach ($lines as $line) {
            if (trim($line) === '') {
                continue;
            }
            $indent = strlen($line) - strlen(ltrim($line));
            $minIndent = min($minIndent, $indent);
        }

        if ($minIndent === 0 || $minIndent === PHP_INT_MAX) {
            return trim($html);
        }

        // Remove the common indentation from each line
        $dedented = array_map(function ($line) use ($minIndent) {
            return strlen($line) >= $minIndent ? substr($line, $minIndent) : $line;
        }, $lines);

        return implode("\n", $dedented);
    }

    /**
     * Placeholders of a cancellation confirmation, taken from the cancelled
     * membership itself: after an immediate cancellation it is no longer the
     * member's active one. Covers what § 312k (4) BGB requires the confirmation
     * to state. [Enddatum] is overridden as well, because templates written
     * before these placeholders existed use it for the end of the membership.
     */
    public function buildCancellationPlaceholders(Membership $membership): array
    {
        $endDate = $membership->cancellation_date?->format('d.m.Y') ?? '';

        return [
            '[Kuendigungseingang]' => $membership->cancellation_received_at
                ? $membership->cancellation_received_at->format('d.m.Y, H:i').' Uhr'
                : '',
            '[Kuendigungstermin]' => $endDate,
            '[Kuendigungsgrund]' => $membership->cancellation_reason ?? '',
            '[Vertragsnummer]' => (string) $membership->id,
            '[Tarif-Name]' => $membership->membershipPlan?->name ?? '',
            '[Enddatum]' => $endDate,
        ];
    }

    /**
     * Placeholders of a confirmed pause: period and the contract end it moved to.
     */
    public function buildPausePlaceholders(Membership $membership): array
    {
        return [
            '[Pausenbeginn]' => $membership->pause_start_date?->format('d.m.Y') ?? '',
            '[Pausenende]' => $membership->pause_end_date?->format('d.m.Y') ?? '',
            '[Vertragsende]' => $membership->end_date?->format('d.m.Y') ?? 'unbefristet',
            '[Vertragsnummer]' => (string) $membership->id,
            '[Tarif-Name]' => $membership->membershipPlan?->name ?? '',
        ];
    }

    /**
     * Build placeholder data array from gym, member and additional data.
     */
    public function buildPlaceholderData(Gym $gym, ?Member $member = null, array $additionalData = []): array
    {
        $data = [];

        // Member data
        if ($member) {
            $data = array_merge($data, [
                '[Vorname]' => $member->first_name ?? '',
                '[Nachname]' => $member->last_name ?? '',
                '[Anrede]' => $this->getAnrede($member),
                '[E-Mail]' => $member->email ?? '',
                '[Mitgliedsnummer]' => $member->member_number ?? '',
            ]);
        } else {
            $data = array_merge($data, [
                '[Vorname]' => '',
                '[Nachname]' => '',
                '[Anrede]' => '',
                '[E-Mail]' => '',
                '[Mitgliedsnummer]' => '',
            ]);
        }

        // Gym data
        $data = array_merge($data, [
            '[Fitnessstudio-Name]' => $gym->name ?? '',
            '[Adresse]' => $this->formatAddress($gym),
            '[Telefon]' => $gym->phone ?? '',
            '[Studio-E-Mail]' => $gym->email ?? '',
            '[Website]' => $gym->website ?? '',
        ]);

        // System data
        $data = array_merge($data, [
            '[Mitgliederbereich-Link]' => $this->generateMemberPortalLink($gym),
            '[Datum]' => now()->format('d.m.Y'),
            '[Uhrzeit]' => now()->format('H:i'),
        ]);

        // Payment data
        $data['[Mollie-Zahlungslink]'] = $additionalData['checkout_url'] ?? '';

        // Contract data (if member has active contract)
        // Prioritize linked paid membership if available (e.g., when current membership is a free trial)
        if ($member && $member->activeMembership()) {
            $contract = $member->activeMembership();

            // If current membership has a linked paid membership, use that for contract data
            if ($contract->linkedPaidMembership) {
                $contract = $contract->linkedPaidMembership;
            }

            $data = array_merge($data, [
                '[Vertragslaufzeit]' => $contract->membershipPlan->commitment_months.' Monate',
                '[Monatsbeitrag]' => number_format($contract->membershipPlan->price, 2, ',', '.'),
                '[Startdatum]' => $contract->start_date ? $contract->start_date->format('d.m.Y') : '',
                '[Enddatum]' => $contract->end_date ? $contract->end_date->format('d.m.Y') : '',
            ]);
        } else {
            $data = array_merge($data, [
                '[Vertragslaufzeit]' => '',
                '[Monatsbeitrag]' => '',
                '[Startdatum]' => '',
                '[Enddatum]' => '',
            ]);
        }

        return array_merge($data, $additionalData);
    }

    private function getAnrede(?Member $member): string
    {
        if (! $member) {
            return '';
        }

        return $member->salutation ?? '';
    }

    private function formatAddress(Gym $gym): string
    {
        $parts = array_filter([
            $gym->address,
            $gym->postal_code.' '.$gym->city,
        ]);

        return implode(', ', $parts);
    }

    private function generateMemberPortalLink(Gym $gym): string
    {
        return config('app.pwa_url')."/{$gym->slug}";
    }
}
