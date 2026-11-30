<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Models\Member;
use App\Models\PaymentMethod;
use App\Services\MollieService;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

class PaymentMethodController extends Controller
{
    use AuthorizesRequests;

    public function store(Request $request, Member $member)
    {
        // Ensure user can only access payment methods from their gym
        $this->authorize('create', PaymentMethod::class);
        $this->authorize('update', $member);

        $validated = $request->validate([
            'type' => 'required|in:sepa_direct_debit,creditcard,banktransfer,cash,invoice,mollie_creditcard,mollie_directdebit,mollie_klarna,mollie_paypal',
            'status' => 'required|in:active,pending',
            'is_default' => 'boolean',
            // SEPA
            'iban' => 'required_if:type,sepa_direct_debit|nullable|string', // TODO: Benutze Funktion validateIban aus WidgetService
            'account_holder' => 'nullable|string',
            'bank_name' => 'nullable|string',
            'sepa_mandate_acknowledged' => 'boolean',
            'requires_mandate' => 'boolean',
            // Credit Card
            'last_four' => 'required_if:type,creditcard|nullable|digits:4',
            'cardholder_name' => 'required_if:type,creditcard|nullable|string',
            'expiry_date' => 'required_if:type,creditcard|nullable|date',
            // Bank Transfer
            'notes' => 'nullable|string',
        ]);

        // Wenn als Standard gesetzt, alle anderen deaktivieren
        if ($validated['is_default']) {
            $member->paymentMethods()->update(['is_default' => false]);
        }

        // SEPA-spezifische Logik
        if ($validated['type'] === 'sepa_direct_debit') {
            $paymentMethod = PaymentMethod::createSepaPaymentMethod(
                $member,
                $validated['sepa_mandate_acknowledged'] ?? false
            );

            $paymentMethod->update([
                'iban' => $validated['iban'],
                'account_holder' => $validated['account_holder'] ?? null,
                'bank_name' => $validated['bank_name'] ?? null,
                'is_default' => $validated['is_default'] ?? false,
            ]);
        } elseif ($validated['type'] === 'mollie_directdebit') {
            $validated['sepa_mandate_status'] = 'pending';

            /** @var PaymentMethod $paymentMethod */
            $paymentMethod = $member->paymentMethods()->create($validated);

            // Wenn SEPA-Mandat anerkannt wurde, aktiviere es und sende an Mollie
            if ($validated['sepa_mandate_acknowledged']) {
                app(MollieService::class)->handleMolliePaymentMethod($member, $paymentMethod);
            }
        } elseif ($validated['type'] === 'mollie_creditcard') {
            /** @var PaymentMethod $paymentMethod */
            $paymentMethod = $member->paymentMethods()->create($validated);

            app(MollieService::class)->handleMolliePaymentMethod($member, $paymentMethod);
        } else {
            $paymentMethod = $member->paymentMethods()->create($validated);
        }

        return back()->with('success', 'Zahlungsmethode erfolgreich hinzugefügt.');
    }

    public function setAsDefault(Member $member, PaymentMethod $paymentMethod)
    {
        // Ensure user can only modify payment methods from their gym
        $this->authorize('update', $paymentMethod);

        // Alle anderen als nicht-Standard setzen
        $member->paymentMethods()->update(['is_default' => false]);

        // Diese als Standard setzen
        $paymentMethod->update(['is_default' => true]);

        return back()->with('success', 'Zahlungsmethode als Standard gesetzt.');
    }

    public function update(Request $request, Member $member, PaymentMethod $paymentMethod)
    {
        // Ensure user can only modify payment methods from their gym
        $this->authorize('update', $paymentMethod);

        $validated = $request->validate([
            'status' => 'required|in:active,pending,expired,failed',
            'is_default' => 'boolean',
            // SEPA fields
            'iban' => 'nullable|string',
            'account_holder' => 'nullable|string',
            'bank_name' => 'nullable|string',
            'sepa_mandate_status' => 'nullable|in:pending,signed,active,revoked,expired',
            'sepa_mandate_reference' => 'nullable|string',
            // Credit card fields
            'last_four' => 'nullable|digits:4',
            'cardholder_name' => 'nullable|string',
            'expiry_date' => 'nullable|date',
        ]);

        if ($validated['is_default']) {
            $member->paymentMethods()
                ->where('id', '!=', $paymentMethod->id)
                ->update(['is_default' => false]);
        }

        // Typ kann nicht geändert werden
        unset($validated['type']);

        $paymentMethod->update($validated);

        return back()->with('success', 'Zahlungsmethode aktualisiert.');
    }

    public function deactivate(Member $member, PaymentMethod $paymentMethod)
    {
        // Ensure user can only modify payment methods from their gym
        $this->authorize('update', $paymentMethod);

        $paymentMethod->update(['status' => 'expired']);

        return back()->with('success', 'Zahlungsmethode deaktiviert.');
    }

    /**
     * Removes a retired payment method.
     *
     * Guarded by the policy to expired methods, so account data that is still
     * being billed against cannot be dropped. The model is soft deleted, which
     * keeps it available for an audit of past payments.
     */
    public function destroy(Member $member, PaymentMethod $paymentMethod)
    {
        $this->authorize('delete', $paymentMethod);

        $paymentMethod->delete();

        return back()->with('success', 'Zahlungsmethode gelöscht.');
    }

    /**
     * Markiert ein SEPA-Mandat als unterschrieben
     */
    public function markSepaMandateAsSigned(Member $member, PaymentMethod $paymentMethod)
    {
        // Ensure user can only modify payment methods from their gym
        $this->authorize('update', $paymentMethod);

        // Validierung: Nur SEPA-Zahlungsmethoden mit pending Mandat
        if (! $paymentMethod->requiresSepaMandate()) {
            return back()->with('error', 'Diese Zahlungsmethode benötigt kein SEPA-Mandat.');
        }

        if ($paymentMethod->sepa_mandate_status !== 'pending') {
            return back()->with('error', 'Das SEPA-Mandat hat bereits einen anderen Status.');
        }

        // Mandat als unterschrieben markieren
        $success = $paymentMethod->markSepaMandateAsSigned();

        if ($success) {
            return back()->with('success', 'SEPA-Mandat wurde als unterschrieben markiert.');
        }

        return back()->with('error', 'Das SEPA-Mandat konnte nicht als unterschrieben markiert werden.');
    }

    /**
     * Aktiviert ein unterschriebenes SEPA-Mandat
     */
    public function activateSepaMandate(Member $member, PaymentMethod $paymentMethod)
    {
        // Ensure user can only modify payment methods from their gym
        $this->authorize('update', $paymentMethod);

        if (! $paymentMethod->requiresSepaMandate()) {
            return back()->with('error', 'Diese Zahlungsmethode benötigt kein SEPA-Mandat.');
        }

        if ($paymentMethod->sepa_mandate_status !== 'signed') {
            return back()->with('error', 'Das SEPA-Mandat muss erst unterschrieben sein, bevor es aktiviert werden kann.');
        }

        if ($paymentMethod->type == 'mollie_directdebit') {
            // Mandat ggf. bei Mollie anlegen
            $success = app(MollieService::class)->handleMolliePaymentMethod($member, $paymentMethod);
        } else {
            // Hole Creditor ID aus den Gym-Einstellungen (falls vorhanden)
            $creditorId = $member->gym->sepa_creditor_id ?? null;
            // Mandat intern aktivieren
            $success = $paymentMethod->activateSepaMandate($creditorId);
        }

        if ($success) {
            return back()->with('success', 'SEPA-Mandat wurde aktiviert und kann nun für Lastschriften verwendet werden.');
        }

        return back()->with('error', 'Das SEPA-Mandat konnte nicht aktiviert werden.');
    }

    /**
     * Returns the masked IBAN Mollie holds for a direct debit mandate.
     *
     * Loaded lazily by the payments tab: Mollie keeps the account data once a
     * mandate is issued, so the local copy may be empty or outdated. Only the
     * masked number is returned, the full IBAN never reaches the browser here.
     */
    public function mollieIban(Member $member, PaymentMethod $paymentMethod): JsonResponse
    {
        $this->authorize('view', $paymentMethod);

        return $this->fetchMollieIban(
            $member,
            $paymentMethod,
            fn (MollieService $mollie) => $mollie->getMaskedMandateIban(
                $member->gym,
                $paymentMethod->mollie_customer_id,
                $paymentMethod->mollie_mandate_id
            ),
            fn (string $maskedIban) => response()->json(['masked_iban' => $maskedIban])
        );
    }

    /**
     * Returns the full IBAN Mollie holds for a direct debit mandate.
     *
     * Requested only when an operator explicitly reveals the IBAN in the edit
     * dialog, so it can be checked or corrected. Restricted to users who may
     * edit the payment method, never cached, and every reveal is logged
     * (without the IBAN itself).
     */
    public function revealMollieIban(Request $request, Member $member, PaymentMethod $paymentMethod): JsonResponse
    {
        $this->authorize('update', $paymentMethod);

        return $this->fetchMollieIban(
            $member,
            $paymentMethod,
            fn (MollieService $mollie) => $mollie->getMandateIban(
                $member->gym,
                $paymentMethod->mollie_customer_id,
                $paymentMethod->mollie_mandate_id
            ),
            function (string $iban) use ($request, $member, $paymentMethod) {
                Log::info('Mollie IBAN revealed', [
                    'user_id' => $request->user()->id,
                    'gym_id' => $member->gym_id,
                    'payment_method_id' => $paymentMethod->id,
                ]);

                return response()
                    ->json(['iban' => $iban])
                    ->header('Cache-Control', 'no-store, private');
            }
        );
    }

    /**
     * Shared lookup of the account data Mollie holds for a linked direct debit.
     *
     * @param  callable(MollieService): ?string  $lookup
     * @param  callable(string): JsonResponse  $respond
     */
    private function fetchMollieIban(Member $member, PaymentMethod $paymentMethod, callable $lookup, callable $respond): JsonResponse
    {
        if (
            $paymentMethod->type !== 'mollie_directdebit'
            || blank($paymentMethod->mollie_customer_id)
            || blank($paymentMethod->mollie_mandate_id)
        ) {
            return response()->json([
                'message' => 'Diese Zahlungsmethode ist nicht mit Mollie verknüpft.',
            ], 422);
        }

        try {
            $iban = $lookup(app(MollieService::class));
        } catch (\Throwable $e) {
            report($e);

            return response()->json([
                'message' => 'Die IBAN konnte nicht von Mollie abgerufen werden.',
            ], 502);
        }

        if ($iban === null) {
            return response()->json([
                'message' => 'Bei Mollie ist für dieses Mandat keine IBAN hinterlegt.',
            ], 404);
        }

        return $respond($iban);
    }

    /**
     * Transfers a subsequently corrected IBAN to Mollie and renews the mandate.
     *
     * Mollie holds the account data itself, so a locally changed IBAN only
     * reaches the payment provider once the existing mandate is revoked and
     * re-issued with the new details.
     */
    public function syncMollieMandate(Member $member, PaymentMethod $paymentMethod)
    {
        // Ensure user can only modify payment methods from their gym
        $this->authorize('update', $paymentMethod);

        if ($paymentMethod->type !== 'mollie_directdebit') {
            return back()->with('error', 'Diese Zahlungsmethode wird nicht über Mollie abgerechnet.');
        }

        if ($paymentMethod->sepa_mandate_status !== 'active') {
            return back()->with('error', 'Nur ein aktives SEPA-Mandat kann zu Mollie übertragen werden.');
        }

        if (blank($paymentMethod->iban)) {
            return back()->with('error', 'Es ist keine neue IBAN hinterlegt, die übertragen werden könnte.');
        }

        try {
            $success = app(MollieService::class)->handleMolliePaymentMethod($member, $paymentMethod);
        } catch (\Throwable $e) {
            report($e);

            return back()->with('error', 'Die IBAN konnte nicht an Mollie übertragen werden.');
        }

        if ($success) {
            return back()->with('success', 'Die IBAN wurde an Mollie übertragen und das SEPA-Mandat erneuert.');
        }

        return back()->with('error', 'Die IBAN konnte nicht an Mollie übertragen werden.');
    }
}
