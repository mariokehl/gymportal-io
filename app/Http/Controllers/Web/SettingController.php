<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Http\Requests\Settings\UpdateGymSymbolRequest;
use App\Models\Gym;
use App\Models\GymLegalUrl;
use App\Models\GymUser;
use App\Models\User;
use App\Rules\SafeCss;
use App\Services\CssSanitizer;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class SettingController extends Controller
{
    use AuthorizesRequests;

    /**
     * Show the settings page of the current gym.
     *
     * @return Response|RedirectResponse
     */
    public function index()
    {
        /** @var User $user */
        $user = Auth::user();
        $currentGym = $user->currentGym;

        if (! $currentGym) {
            return redirect()->route('dashboard')->with('error', 'Kein Gym gefunden.');
        }

        $gymUsers = GymUser::where('gym_id', $currentGym->id)
            ->with('user')
            ->orderBy('created_at', 'desc')
            ->get();

        $pendingInvitations = $currentGym->invitations()
            ->orderBy('created_at', 'desc')
            ->get(['id', 'email', 'role', 'created_at']);

        return Inertia::render('Settings/Index', [
            'currentGym' => $currentGym,
            'gymUsers' => $gymUsers,
            'pendingInvitations' => $pendingInvitations,
            'user' => $user,
            // Inline editing of a team member's name is reserved for the gym
            // owner.
            'isGymOwner' => $user->id === $currentGym->owner_id,
        ]);
    }

    /**
     * Persist the symbol shown in the sidebar and the organization switcher.
     *
     * @param  UpdateGymSymbolRequest  $request  Symbol type and emoji
     * @param  Gym  $gym  The gym to update
     * @return JsonResponse
     */
    public function updateGymSymbol(UpdateGymSymbolRequest $request, Gym $gym)
    {
        $this->authorize('update', $gym);

        $validated = $request->validated();

        $gym->update([
            'symbol_type' => $validated['symbol_type'],
            // The emoji is only kept while the emoji symbol is active, so
            // switching back to the initial does not leave a stale value.
            'symbol_emoji' => $validated['symbol_type'] === Gym::SYMBOL_TYPE_EMOJI
                ? $validated['symbol_emoji']
                : null,
            'symbol_color' => $validated['symbol_color'],
        ]);

        return response()->json([
            'success' => true,
            'symbol' => $gym->getSymbol(),
            'message' => 'Das Symbol der Organisation wurde erfolgreich aktualisiert.',
        ]);
    }

    /**
     * Update the master data of a gym.
     *
     * @param  Request  $request  The gym master data
     * @param  Gym  $gym  The gym to update
     * @return JsonResponse
     */
    public function updateGym(Request $request, Gym $gym)
    {
        // Check that the user is authorized
        $this->authorize('update', $gym);

        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'display_name' => 'nullable|string|max:255',
            'slug' => [
                'required',
                'string',
                'max:255',
                'regex:/^[a-z0-9-]+$/',
                Rule::unique('gyms', 'slug')->ignore($gym->id),
            ],
            'description' => 'nullable|string|max:1000',
            'address' => 'nullable|string|max:255',
            'city' => 'nullable|string|max:255',
            'postal_code' => 'nullable|string|max:20',
            'country' => 'required|string|max:2',
            'latitude' => 'nullable|numeric|between:-90,90',
            'longitude' => 'nullable|numeric|between:-180,180',
            'phone' => 'nullable|string|max:50',
            'email' => 'nullable|email|max:255',
            'account_holder' => 'nullable|string|max:255',
            'iban' => 'nullable|string|max:34',
            'bic' => 'nullable|string|max:11',
            'creditor_identifier' => 'nullable|string|max:35',
            'website' => 'nullable|url|max:255',
            'contracts_start_first_of_month' => 'boolean',
            'free_trial_membership_name' => 'nullable|string|max:255',
        ]);

        $gym->update($validated);

        return response()->json([
            'success' => true,
            'gym' => $gym,
            'message' => 'Organisation wurde erfolgreich aktualisiert.',
        ]);
    }

    /**
     * Upload a new logo for a gym and replace the previous one.
     *
     * @param  Request  $request  The logo file and gym_id
     * @return RedirectResponse
     */
    public function uploadLogo(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'logo' => [
                'required',
                'file',
                'image',
                'mimes:png,jpg,jpeg,gif',
                'max:10240', // 10MB in Kilobytes
            ],
            'gym_id' => 'required|exists:gyms,id',
        ], [
            'logo.required' => 'Bitte wählen Sie eine Datei aus.',
            'logo.file' => 'Die hochgeladene Datei ist ungültig.',
            'logo.image' => 'Die Datei muss ein Bild sein.',
            'logo.mimes' => 'Nur PNG, JPG und GIF Dateien sind erlaubt.',
            'logo.max' => 'Die Datei darf maximal 10 MB groß sein.',
            'gym_id.required' => 'Fitnessstudio ID ist erforderlich.',
            'gym_id.exists' => 'Fitnessstudio nicht gefunden.',
        ]);

        if ($validator->fails()) {
            return back()->withErrors($validator);
        }

        try {
            $file = $request->file('logo');
            $gym = Gym::findOrFail($request->gym_id);

            $this->authorize('update', $gym);

            // Delete the previous logo, if any
            if ($gym->logo_path) {
                Storage::disk('public')->delete($gym->logo_path);
            }

            // Generate a unique file name
            $fileName = time().'_'.uniqid().'.'.$file->getClientOriginalExtension();

            // Store the file in the logos folder
            $logoPath = $file->storeAs('logos', $fileName, 'public');

            // Update the gym model
            $gym->update(['logo_path' => $logoPath]);

            return back()->with([
                'success' => 'Logo wurde erfolgreich hochgeladen.',
                'logoPath' => Storage::url($logoPath),
            ]);

        } catch (\Exception $e) {
            return back()->withErrors([
                'logo' => 'Fehler beim Hochladen der Datei. Bitte versuchen Sie es erneut.',
            ]);
        }
    }

    /**
     * Delete the logo of a gym.
     *
     * @param  Request  $request  The gym_id of the gym
     * @return RedirectResponse
     */
    public function deleteLogo(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'gym_id' => 'required|exists:gyms,id',
        ]);

        if ($validator->fails()) {
            return back()->withErrors($validator);
        }

        try {
            $gym = Gym::findOrFail($request->gym_id);

            $this->authorize('update', $gym);

            if ($gym->logo_path) {
                Storage::disk('public')->delete($gym->logo_path);
                $gym->update(['logo_path' => null]);
            }

            return back()->with('success', 'Logo wurde erfolgreich entfernt.');

        } catch (\Exception $e) {
            return back()->withErrors([
                'logo' => 'Fehler beim Löschen des Logos.',
            ]);
        }
    }

    /**
     * Change the role of a team member.
     *
     * @param  Request  $request  The new role
     * @param  GymUser  $gymUser  The team membership to change
     * @return RedirectResponse|JsonResponse
     */
    public function updateGymUser(Request $request, GymUser $gymUser)
    {
        // Check that the user is authorized
        $this->authorize('update', $gymUser->gym);

        $validated = $request->validate([
            'role' => 'required|in:admin,staff,trainer',
        ]);

        // Prevent the owner from changing their own role
        if ($gymUser->user_id === Auth::id() && $gymUser->role === 'owner') {
            return redirect()->back()->with('error', 'Sie können Ihre eigene Besitzer-Rolle nicht ändern.');
        }

        $gymUser->update($validated);

        return response()->json([
            'success' => true,
            'gym_user' => $gymUser,
            'message' => 'Benutzerrolle wurde erfolgreich aktualisiert.',
        ]);
    }

    /**
     * Rename a team member (gym owner only).
     *
     * @param  Request  $request  The new first and last name
     * @param  GymUser  $gymUser  The team membership to rename
     * @return JsonResponse
     */
    public function updateGymUserName(Request $request, GymUser $gymUser)
    {
        // Only the gym owner may change a team member's name. GymPolicy::delete
        // is owner-only (unlike update/manage, which also allow admins) and
        // matches this restriction exactly.
        $this->authorize('delete', $gymUser->gym);

        $validated = $request->validate([
            'first_name' => 'required|string|max:255',
            'last_name' => 'required|string|max:255',
        ]);

        $gymUser->user->update($validated);

        return response()->json([
            'success' => true,
            'user' => [
                'id' => $gymUser->user->id,
                'first_name' => $gymUser->user->first_name,
                'last_name' => $gymUser->user->last_name,
                'email' => $gymUser->user->email,
            ],
            'message' => 'Name wurde erfolgreich aktualisiert.',
        ]);
    }

    /**
     * Remove a team member from the gym.
     *
     * @param  GymUser  $gymUser  The team membership to remove
     * @return RedirectResponse|JsonResponse
     */
    public function destroyGymUser(GymUser $gymUser)
    {
        // Check that the user is authorized
        $this->authorize('update', $gymUser->gym);

        // Prevent the owner from removing themselves
        if ($gymUser->user_id === Auth::id() && $gymUser->role === 'owner') {
            return redirect()->back()->with('error', 'Sie können sich nicht selbst aus dem Team entfernen.');
        }

        $gymUser->delete();

        return response()->json([
            'success' => true,
            'message' => 'Benutzer wurde erfolgreich aus dem Team entfernt.',
        ]);
    }

    /**
     * Return the legal URLs of the current gym, keyed by type.
     *
     * @return JsonResponse
     */
    public function getLegalUrls()
    {
        /** @var User $user */
        $user = Auth::user();
        $currentGym = $user->currentGym;

        if (! $currentGym) {
            return response()->json(['error' => 'Kein Gym gefunden.'], 404);
        }

        $legalUrls = $currentGym->legalUrls()->get()->map(function ($url) {
            return [
                'id' => $url->id,
                'type' => $url->type,
                'label' => $url->label,
                'url' => $url->url,
                'version' => $url->version,
                'valid_from' => $url->valid_from?->format('Y-m-d'),
                'version_label' => $url->versionLabel(),
            ];
        });

        return response()->json([
            'success' => true,
            'legal_urls' => $legalUrls,
            'available_types' => GymLegalUrl::getTypes(),
        ]);
    }

    /**
     * Create or update the legal URL of one type, including its version label
     * and validity date.
     *
     * @param  Request  $request  type, url, version and valid_from
     * @return JsonResponse
     */
    public function storeLegalUrl(Request $request)
    {
        /** @var User $user */
        $user = Auth::user();
        $currentGym = $user->currentGym;

        if (! $currentGym) {
            return response()->json(['error' => 'Kein Gym gefunden.'], 404);
        }

        $this->authorize('update', $currentGym);

        $validated = $request->validate([
            'type' => 'required|string|in:'.implode(',', array_keys(GymLegalUrl::getTypes())),
            'url' => 'required|url|max:2048',
            'version' => 'nullable|string|max:50',
            'valid_from' => 'nullable|date',
        ]);

        $legalUrl = GymLegalUrl::updateOrCreate(
            [
                'gym_id' => $currentGym->id,
                'type' => $validated['type'],
            ],
            [
                'url' => $validated['url'],
                'version' => $validated['version'] ?? null,
                'valid_from' => $validated['valid_from'] ?? null,
            ]
        );

        return response()->json([
            'success' => true,
            'legal_url' => [
                'id' => $legalUrl->id,
                'type' => $legalUrl->type,
                'label' => $legalUrl->label,
                'url' => $legalUrl->url,
                'version' => $legalUrl->version,
                'valid_from' => $legalUrl->valid_from?->format('Y-m-d'),
                'version_label' => $legalUrl->versionLabel(),
            ],
            'message' => 'URL wurde erfolgreich gespeichert.',
        ]);
    }

    /**
     * Delete a legal URL of the current gym.
     *
     * @param  GymLegalUrl  $legalUrl  The legal URL to delete
     * @return JsonResponse
     */
    public function destroyLegalUrl(GymLegalUrl $legalUrl)
    {
        /** @var User $user */
        $user = Auth::user();
        $currentGym = $user->currentGym;

        if (! $currentGym || $legalUrl->gym_id !== $currentGym->id) {
            return response()->json(['error' => 'Nicht autorisiert.'], 403);
        }

        $this->authorize('update', $currentGym);

        $legalUrl->delete();

        return response()->json([
            'success' => true,
            'message' => 'URL wurde erfolgreich gelöscht.',
        ]);
    }

    /**
     * Update the contract settings of the current gym.
     *
     * @param  Request  $request  Contract settings and gym-level contract fields
     * @return JsonResponse
     */
    public function updateContractSettings(Request $request)
    {
        /** @var User $user */
        $user = Auth::user();
        $gym = $user->currentGym;

        if (! $gym) {
            return response()->json(['error' => 'Kein Gym gefunden.'], 404);
        }

        $this->authorize('update', $gym);

        $validated = $request->validate([
            'signing_method' => 'required|in:offline,online',
            'contract_template_body' => 'nullable|string',
            'contract_template_subject' => 'nullable|string|max:255',
            'contracts_start_first_of_month' => 'nullable|boolean',
            'free_trial_membership_name' => 'nullable|string|max:255',
        ]);

        // Store gym-level fields separately
        $gymFields = [];
        if (array_key_exists('contracts_start_first_of_month', $validated)) {
            $gymFields['contracts_start_first_of_month'] = $validated['contracts_start_first_of_month'];
        }
        if (array_key_exists('free_trial_membership_name', $validated)) {
            $gymFields['free_trial_membership_name'] = $validated['free_trial_membership_name'];
        }

        // Store the contract settings (JSON)
        $contractSettings = [
            'signing_method' => $validated['signing_method'],
            'contract_template_body' => $validated['contract_template_body'] ?? null,
            'contract_template_subject' => $validated['contract_template_subject'] ?? null,
        ];

        $gym->update(array_merge($gymFields, [
            'contract_settings' => $contractSettings,
        ]));

        return response()->json([
            'success' => true,
            'contract_settings' => $gym->fresh()->contract_settings,
            'message' => 'Vertragseinstellungen wurden erfolgreich aktualisiert.',
        ]);
    }

    /**
     * Render the contract template with sample data as a preview.
     *
     * @param  Request  $request  The contract_template_body to render
     * @return JsonResponse
     */
    public function previewContractTemplate(Request $request)
    {
        /** @var User $user */
        $user = Auth::user();
        $gym = $user->currentGym;

        if (! $gym) {
            return response()->json(['error' => 'Kein Gym gefunden.'], 404);
        }

        $templateBody = $request->input('contract_template_body', '');

        $sampleData = [
            '[Vorname]' => 'Max',
            '[Nachname]' => 'Mustermann',
            '[Anrede]' => 'Herr',
            '[E-Mail]' => 'max.mustermann@example.com',
            '[Mitgliedsnummer]' => 'W001'.date('y').'0001',
            '[Geburtsdatum]' => '15.03.1990',
            '[Strasse]' => 'Musterstraße 42',
            '[PLZ]' => '10115',
            '[Ort]' => 'Berlin',
            '[Fitnessstudio-Name]' => $gym->name,
            '[Adresse]' => ($gym->address ?? '').', '.($gym->postal_code ?? '').' '.($gym->city ?? ''),
            '[Telefon]' => $gym->phone ?? '',
            '[Studio-E-Mail]' => $gym->email ?? '',
            '[Website]' => $gym->website ?? '',
            '[Vertragslaufzeit]' => '12 Monate',
            '[Monatsbeitrag]' => '49,90',
            '[Startdatum]' => now()->format('d.m.Y'),
            '[Enddatum]' => now()->addYear()->format('d.m.Y'),
            '[Vertragsnummer]' => '12345',
            '[Vertragsdatum]' => now()->format('d.m.Y'),
            '[Tarif-Name]' => 'Premium Mitgliedschaft',
            '[Abrechnungszyklus]' => 'Monatlich',
            '[Kuendigungsfrist]' => '1 Monat',
            '[Aktivierungsgebuehr]' => 'Keine',
            '[Aufnahmegebuehr]' => 'Keine',
            '[Zusatzleistungen]' => '<ul><li>Trainereinweisung (60,00 € einmalig)</li></ul>',
            '[Datum]' => now()->format('d.m.Y'),
            '[Uhrzeit]' => now()->format('H:i'),
        ];

        $renderedBody = $templateBody;
        foreach ($sampleData as $placeholder => $value) {
            $renderedBody = str_replace($placeholder, $value, $renderedBody);
        }

        return response()->json([
            'preview' => $renderedBody,
            'sample_data' => $sampleData,
        ]);
    }

    /**
     * Update the PWA settings of a gym.
     *
     * @param  Request  $request  The PWA settings
     * @param  Gym  $gym  The gym to update
     * @return JsonResponse
     */
    public function updatePwaSettings(Request $request, Gym $gym)
    {
        $this->authorize('update', $gym);

        $validated = $request->validate([
            'pwa_enabled' => 'boolean',
            'primary_color' => ['nullable', 'string', 'regex:/^#[a-fA-F0-9]{6}$/'],
            'secondary_color' => ['nullable', 'string', 'regex:/^#[a-fA-F0-9]{6}$/'],
            'accent_color' => ['nullable', 'string', 'regex:/^#[a-fA-F0-9]{6}$/'],
            'background_color' => ['nullable', 'string', 'regex:/^#[a-fA-F0-9]{6}$/'],
            'text_color' => ['nullable', 'string', 'regex:/^#[a-fA-F0-9]{6}$/'],
            'pwa_logo_url' => 'nullable|url|max:2048',
            'favicon_url' => 'nullable|url|max:2048',
            'custom_css' => ['nullable', 'string', 'max:10000', new SafeCss],
            'member_app_description' => 'nullable|string|max:500',
            'opening_hours' => 'nullable|array',
            'opening_hours.*.open' => 'nullable|string',
            'opening_hours.*.close' => 'nullable|string',
            'opening_hours.*.closed' => 'nullable|boolean',
            'social_media' => 'nullable|array',
            'social_media.instagram' => 'nullable|url|max:255',
            'social_media.facebook' => 'nullable|url|max:255',
            'social_media.youtube' => 'nullable|url|max:255',
            'social_media.twitter' => 'nullable|url|max:255',
            'social_media.linkedin' => 'nullable|url|max:255',
            'social_media.tiktok' => 'nullable|url|max:255',
            'pwa_settings' => 'nullable|array',
            'pwa_settings.install_prompt_enabled' => 'nullable|boolean',
            'pwa_settings.offline_support_enabled' => 'nullable|boolean',
            'pwa_settings.push_notifications_enabled' => 'nullable|boolean',
            'pwa_settings.background_sync_enabled' => 'nullable|boolean',
            'pwa_settings.pwa_login_disabled' => 'nullable|boolean',
            'pwa_settings.app_store_url_ios' => 'nullable|url|max:2048',
            'pwa_settings.app_store_url_android' => 'nullable|url|max:2048',
        ]);

        // Sanitize custom CSS before storing
        if (isset($validated['custom_css'])) {
            $validated['custom_css'] = CssSanitizer::sanitize($validated['custom_css']);
        }

        $gym->update($validated);

        return response()->json([
            'success' => true,
            'gym' => $gym->fresh(),
            'message' => 'PWA-Einstellungen wurden erfolgreich aktualisiert.',
        ]);
    }
}
