<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Http\Requests\Members\MemberIndexRequest;
use App\Models\FraudCheck;
use App\Models\Gym;
use App\Models\Member;
use App\Models\MemberAccessLog;
use App\Models\MemberDevice;
use App\Models\Membership;
use App\Models\MembershipPlan;
use App\Models\MemberStatusHistory;
use App\Models\PaymentMethod;
use App\Models\SavedFilter;
use App\Models\User;
use App\Rules\MaxAge;
use App\Services\MemberFilterFields;
use App\Services\MemberListService;
use App\Services\MemberService;
use App\Services\MemberStatusService;
use App\Services\NfcTagService;
use App\Services\PaymentService;
use App\Services\SavedFilterService;
use App\Services\StaffCheckInService;
use Carbon\Carbon;
use Exception;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class MemberController extends Controller
{
    use AuthorizesRequests;

    /**
     * Rows per page of the member's check-in history, both for the initial
     * server-side render and for every "Weitere laden" request.
     */
    public const CHECKINS_PAGE_SIZE = 10;

    /**
     * Display the filterable listing of the members.
     *
     * @param  MemberIndexRequest  $request  Filter, sorting and pagination of the listing
     * @param  MemberListService  $memberList  Builds the paginated member list
     * @param  MemberFilterFields  $filterFields  Describes the filterable fields
     * @param  SavedFilterService  $savedFilters  Loads the user's saved filters
     * @return Response
     */
    public function index(MemberIndexRequest $request, MemberListService $memberList, MemberFilterFields $filterFields, SavedFilterService $savedFilters)
    {
        $user = $request->user();
        $gym = $user->currentGym;
        $definition = $memberList->definition($gym, $request->validated('filter'));
        $sortBy = $request->validated('sortBy') ?? 'member_number';
        $sortDirection = $request->validated('sortDirection') ?? 'asc';
        $perPage = $request->perPage();

        if ($request->filled('perPage')) {
            Cookie::queue(MemberListService::PER_PAGE_COOKIE, (string) $perPage, MemberListService::PER_PAGE_COOKIE_MINUTES);
        }

        return Inertia::render('Members/Index', [
            'members' => $memberList->paginate($gym, $definition, $sortBy, $sortDirection, $perPage),
            'filter' => $definition->toArray(),
            'sorting' => ['sortBy' => $sortBy, 'sortDirection' => $sortDirection],
            'perPage' => $perPage,
            'perPageOptions' => MemberListService::PER_PAGE_OPTIONS,
            // Closures: skipped on partial reloads while filtering.
            'filterFields' => fn () => $filterFields->schema($gym),
            'savedFilters' => fn () => $savedFilters->forContext($gym, SavedFilter::CONTEXT_MEMBERS),
            // The unfiltered total counts as a statistic and stays hidden from staff.
            'memberCount' => fn () => $user->can('viewStatistics', Member::class)
                ? Member::where('gym_id', $gym->id)->count()
                : null,
            'canViewStatistics' => $user->can('viewStatistics', Member::class),
            'canExport' => $user->can('export', Member::class),
        ]);
    }

    /**
     * Show the form for creating a new member.
     *
     * @return Response
     */
    public function create()
    {
        $user = Auth::user();

        $membershipPlans = MembershipPlan::where('gym_id', $user->current_gym_id)
            ->where('is_free_trial_plan', 0)
            ->withCount(['memberships' => function ($query) {
                $query->where('status', 'active');
            }])
            ->orderBy('created_at', 'desc')
            ->get();

        /** @var Gym $gym */
        $gym = $user->currentGym;
        $paymentMethods = $gym->getEnabledPaymentMethods(); // Now returns a proper array

        return Inertia::render('Members/Create', [
            'membershipPlans' => $membershipPlans,
            'paymentMethods' => $paymentMethods,
            'gymSettings' => [
                'contracts_start_first_of_month' => $gym->contracts_start_first_of_month,
                'free_trial_membership_name' => $gym->free_trial_membership_name ?? 'Gratis-Testzeitraum',
            ],
        ]);
    }

    /**
     * Store a newly created member in storage.
     *
     * @param  Request  $request  Member data, plan, payment method and guest flag
     * @return RedirectResponse
     */
    public function store(Request $request)
    {
        $this->authorize('create', Member::class);

        /** @var User $user */
        $user = Auth::user();

        /** @var Gym $gym */
        $gym = $user->currentGym;
        $enabledPaymentMethods = array_column($gym->getEnabledPaymentMethods(), 'key');

        // Check whether the member is created as a guest
        $createAsGuest = $request->boolean('create_as_guest');

        // Base validation rules (for all members)
        $rules = [
            'salutation' => ['nullable', Rule::in(['Herr', 'Frau', 'Divers'])],
            'first_name' => ['required', 'string', 'max:255'],
            'last_name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255',
                Rule::unique('members', 'email')
                    ->where('gym_id', $user->current_gym_id)
                    ->whereNull('deleted_at'),
            ],
            'phone' => ['nullable', 'string', 'max:20'],
            'birth_date' => ['nullable', 'date', new MaxAge],
            'custom_member_number' => [
                'nullable',
                'string',
                'max:50',
                Rule::unique('members', 'member_number')
                    ->where('gym_id', $user->current_gym_id)
                    ->whereNull('deleted_at'),
            ],
            'address' => ['nullable', 'string', 'max:255'],
            'address_addition' => ['nullable', 'string', 'max:255'],
            'city' => ['nullable', 'string', 'max:100'],
            'postal_code' => ['nullable', 'string', 'max:20'],
            'country' => ['nullable', 'string', 'max:100'],
            'status' => ['required', Rule::in(['active', 'inactive', 'paused', 'overdue', 'pending', 'extern'])],
            'notes' => ['nullable', 'string'],
            'emergency_contact_name' => ['nullable', 'string', 'max:255'],
            'emergency_contact_phone' => ['nullable', 'string', 'max:20'],
            'legal_guardian_first_name' => ['nullable', 'string', 'max:255'],
            'legal_guardian_last_name' => ['nullable', 'string', 'max:255'],
            'create_as_guest' => ['nullable', 'boolean'],
        ];

        // Additional validation rules for regular members (not guests)
        if (! $createAsGuest) {
            $rules['joined_date'] = ['required', 'date'];
            $rules['allow_past_start_date'] = ['nullable', 'boolean'];
            $rules['billing_anchor_date'] = ['nullable', 'date', 'after_or_equal:joined_date'];
            $rules['payment_method'] = ['required', Rule::in($enabledPaymentMethods)];
            $rules['start_immediately'] = ['nullable', 'boolean'];
            // Only plans of the current gym are selectable, and free trial plans are
            // created implicitly by the free period logic - never chosen by hand.
            $rules['membership_plan_id'] = [
                'required',
                Rule::exists('membership_plans', 'id')
                    ->where('gym_id', $gym->id)
                    ->where('is_free_trial_plan', 0),
            ];
        } else {
            // Optional fields for guests
            $rules['joined_date'] = ['nullable', 'date'];
        }

        $validated = $request->validate($rules);

        // Custom validation for billing_anchor_date - must be on the same day of month as joined_date
        if (! $createAsGuest && ! empty($validated['billing_anchor_date']) && ! empty($validated['joined_date'])) {
            $joinedDate = Carbon::parse($validated['joined_date']);
            $billingDate = Carbon::parse($validated['billing_anchor_date']);

            if ($joinedDate->day !== $billingDate->day) {
                return back()
                    ->withErrors(['billing_anchor_date' => "Das Abrechnungsdatum muss am {$joinedDate->day}. des Monats liegen (wie das Startdatum)."])
                    ->withInput();
            }
        }

        // Member number - use custom if provided, otherwise generate
        $memberData = [];
        if (! empty($validated['custom_member_number'])) {
            $memberData['member_number'] = $validated['custom_member_number'];
        } else {
            $memberData['member_number'] = MemberService::generateMemberNumber($gym, 'M');
        }

        // Add gym_id to the validated data
        $memberData['gym_id'] = $user->current_gym_id;
        $memberData['user_id'] = $user->id;

        // Guest access: create the member as active with guest_access right away
        if ($createAsGuest) {
            $memberData['status'] = 'active';
            $memberData['guest_access'] = true;
            $memberData['guest_access_granted_at'] = now();
            $memberData['guest_access_granted_by'] = $user->id;
            $memberData['joined_date'] = $validated['joined_date'] ?? now()->toDateString();
        } else {
            // Member status for regular members
            $memberData['status'] = 'pending';
        }

        try {
            DB::beginTransaction();

            // Create the member
            $newMember = Member::create(
                array_merge(
                    $validated,
                    $memberData,
                )
            );

            // Guests get neither a membership nor a payment method
            if (! $createAsGuest) {
                // Get membership plan to calculate end date
                $membershipPlan = MembershipPlan::where('id', $validated['membership_plan_id'])
                    ->where('gym_id', $gym->id)
                    ->firstOrFail();

                // Create membership (with optional free period for first-of-month start)
                $memberService = app(MemberService::class);
                $startImmediately = $validated['start_immediately'] ?? false;
                $startDate = Carbon::parse($validated['joined_date']);

                $membershipResult = $memberService->createMembershipWithFreePeriod(
                    $newMember,
                    $membershipPlan,
                    $startDate,
                    'pending',
                    $startImmediately
                );

                $newMembership = $membershipResult['membership'];
                $freeMembership = $membershipResult['free_membership'];

                // Select payment method
                $paymentMethodData = [
                    'member_id' => $newMember->id,
                    'type' => $request->payment_method,
                    'is_default' => true, // Set as default payment method
                ];

                // Check if this payment method requires a mandate
                if (PaymentMethod::typeRequiresMandate($request->payment_method, $gym->getPaymentMethodForKey($request->payment_method))) {
                    $paymentMethodData['status'] = 'pending'; // until the payment details are complete (e.g. SEPA mandate)
                    $paymentMethodData['requires_mandate'] = true;
                    $paymentMethodData['sepa_mandate_status'] = 'pending';
                    $paymentMethodData['sepa_mandate_acknowledged'] = false;
                } else {
                    $paymentMethodData['requires_mandate'] = false;
                }

                $newPaymentMethod = PaymentMethod::create($paymentMethodData);

                // Create Payment
                $paymentService = app(PaymentService::class);
                $paymentService->createSetupFeePayment($newMember, $newMembership, $newPaymentMethod);

                // Pass billing_anchor_date to payment service if provided
                $billingAnchorDate = ! empty($validated['billing_anchor_date'])
                    ? Carbon::parse($validated['billing_anchor_date'])
                    : null;
                $paymentService->createPendingPayment($newMember, $newMembership, $newPaymentMethod, $billingAnchorDate);
            }

            DB::commit();

            // The contract is generated only when the membership is activated (MembershipActivated event)

        } catch (Exception $e) {
            DB::rollBack();

            Log::error('Failed to create member for member', [
                ...$memberData,
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);

            return back()
                ->withErrors(['general' => 'Mitglied konnte nicht gespeichert werden: '.$e->getMessage()])
                ->withInput();
        }

        $successMessage = $createAsGuest
            ? 'Gast-Mitglied wurde erfolgreich erstellt.'
            : 'Mitglied wurde erfolgreich erstellt.';

        return redirect()->route('members.show', ['member' => $newMember->id])
            ->with('success', $successMessage);
    }

    /**
     * Display the specified member.
     *
     * @param  Member  $member  The member to display
     * @return Response
     */
    public function show(Member $member)
    {
        $this->authorize('view', $member);

        $member->load([
            'user',
            'gym',
            'memberships' => function ($query) {
                $query->with(['membershipPlan' => function ($q) {
                    $q->withTrashed();
                }, 'addons']);
            },
            'paymentMethods',
            'payments.chargebacks',
            'payments.refunds',
            // Needed for the is_within_pause flag on each payment
            'payments.membership',
            // The visited location is loaded alongside, so the check-ins tab can
            // mark visits at another location of the organisation as such.
            'checkIns' => function ($query) {
                $query->with('gym:id,name,display_name')
                    ->latest()
                    ->take(self::CHECKINS_PAGE_SIZE);
            },
            'accessConfig.additionalNfcTags',
            'devices',
            // Access history of the "Zugänge" tab. service_name is an accessor
            // and has to be appended explicitly to reach the frontend.
            // Access attempts AND management actions (QR invalidated,
            // configuration changed, ...). Sorted by created_at: only access
            // attempts set accessed_at, so the other actions would otherwise
            // have ended up last with NULL.
            'accessLogs' => function ($query) {
                // Only the newest page; the tab lazy-loads the rest via
                // members.access.logs.
                $query->with('performedBy:id,first_name,last_name')
                    ->latest('created_at')
                    ->take(MemberAccessController::HISTORY_PAGE_SIZE);
            },
            'statusHistory.changedBy:id,first_name,last_name',
            'ageVerifiedByUser:id,first_name,last_name',
            'legalGuardian:id,first_name,last_name,member_number',
        ]);

        // Expose the verified credit balance to the frontend. Appended only here
        // (not globally) so list views never trigger the ledger integrity query,
        // and only when the user is allowed to see the member's credit.
        if (auth()->user()?->can('viewCredit', $member)) {
            $member->append(['credit_balance', 'credit_balance_cents', 'credit_balance_formatted']);
        }

        // Prepare the access history for the frontend.
        $totalAccessLogs = MemberAccessLog::where('member_id', $member->id)->count();

        // Only the newest check-ins are loaded, so the tab badge needs the full
        // count separately.
        $totalCheckIns = $member->checkIns()->count();

        $member->setRelation('access_logs',
            $member->accessLogs->map(fn ($log) => $log->toHistoryEntry())
        );

        // Transform the status history for the frontend
        $member->setRelation('status_history',
            $member->statusHistory->map(function ($history) {
                return [
                    'id' => $history->id,
                    'old_status' => $history->old_status,
                    'new_status' => $history->new_status,
                    'old_status_text' => $history->old_status_text,
                    'new_status_text' => $history->new_status_text,
                    'reason' => $history->reason,
                    'changed_by_name' => $history->changedBy ? $history->changedBy->fullName() : 'System',
                    'metadata' => $history->metadata,
                    'created_at' => $history->created_at->toISOString(),
                    'formatted_date' => $history->created_at->format('d.m.Y H:i'),
                ];
            })
        );

        // Resolve the staff user names for completed add-ons so the frontend can
        // display "erledigt von" without exposing raw user ids.
        $completedByIds = $member->memberships
            ->flatMap(fn ($membership) => $membership->addons)
            ->pluck('pivot.completed_by')
            ->filter()
            ->unique();

        if ($completedByIds->isNotEmpty()) {
            $userNames = User::whereIn('id', $completedByIds)
                ->get(['id', 'first_name', 'last_name'])
                ->mapWithKeys(fn ($user) => [$user->id => $user->fullName()]);

            $member->memberships->each(function ($membership) use ($userNames) {
                $membership->addons->each(function ($addon) use ($userNames) {
                    $addon->pivot->completed_by_name = $addon->pivot->completed_by
                        ? ($userNames[$addon->pivot->completed_by] ?? null)
                        : null;
                });
            });
        }

        // Add-ons that can still be booked per membership: active add-ons that
        // are assigned to the membership's plan and not booked yet. Keyed by
        // membership id so the frontend can offer them per membership.
        $bookableAddons = $member->memberships->mapWithKeys(function ($membership) {
            $bookedIds = $membership->addons->pluck('id')->all();

            $available = $membership->membershipPlan
                ? $membership->membershipPlan->addons()
                    ->where('is_active', true)
                    ->whereNotIn('addons.id', $bookedIds)
                    ->orderBy('name')
                    ->get()
                    ->map(fn ($addon) => [
                        'id' => $addon->id,
                        'name' => $addon->name,
                        'description' => $addon->description,
                        'price' => $addon->price,
                        'mode' => $addon->pivot->mode,
                        'billing_type' => $addon->billing_type,
                        'service_type' => $addon->service_type,
                    ])
                    ->values()
                : collect();

            return [$membership->id => $available];
        });

        // Get available membership plans for adding new memberships
        $membershipPlans = MembershipPlan::where('gym_id', $member->gym_id)
            ->where('is_free_trial_plan', 0)
            ->orderBy('name')
            ->get();

        // Load the fraud check, if any (for the warning banner)
        $fraudCheck = FraudCheck::where('member_id', $member->id)
            ->where('action', 'flagged')
            ->with('blocklistEntry:id,reason,notes')
            ->latest('checked_at')
            ->first();

        // The member's currently open visit, so the detail page can offer
        // "einchecken" or "auschecken" instead of guessing from the check-in
        // list (whose newest entry may be an already closed visit).
        $openCheckin = app(StaffCheckInService::class)->openCheckIn($member, $member->gym);

        return Inertia::render('Members/Show', [
            'member' => $member,
            'openCheckin' => $openCheckin ? [
                'id' => $openCheckin->id,
                'check_in_time' => $openCheckin->check_in_time->toISOString(),
            ] : null,
            'availablePaymentMethods' => $member->gym->getEnabledPaymentMethods(),
            'membershipPlans' => $membershipPlans,
            'bookableAddons' => $bookableAddons,
            'updatedPayments' => session('updated_payments', false) ? $member->payments : null,
            'contractsEnabled' => $member->gym->isOnlineContractEnabled(),
            'maxDevicesPerMember' => MemberDevice::maxDevicesPerMember(),
            'fraudCheck' => $fraudCheck,
            // Drives the "Weitere laden" button of the access history.
            'accessLogsTotal' => $totalAccessLogs,
            // Drives the badge on the check-ins tab.
            'checkInsTotal' => $totalCheckIns,
        ]);
    }

    /**
     * Update the specified member in storage.
     *
     * @param  Request  $request  The changed member data
     * @param  Member  $member  The member to update
     * @return RedirectResponse
     */
    public function update(Request $request, Member $member)
    {
        // Ensure the member belongs to the current gym
        $this->authorize('update', $member);

        $validated = $request->validate([
            'member_number' => [
                'required',
                'string',
                'max:50',
                Rule::unique('members', 'member_number')
                    ->ignore($member->id)
                    ->where('gym_id', $member->gym_id)
                    ->whereNull('deleted_at'),
            ],
            'salutation' => ['nullable', Rule::in(['Herr', 'Frau', 'Divers'])],
            'first_name' => ['required', 'string', 'max:255'],
            'last_name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255',
                Rule::unique('members', 'email')
                    ->ignore($member->id)
                    ->where('gym_id', $member->gym_id)
                    ->whereNull('deleted_at'),
            ],
            'phone' => ['nullable', 'string', 'max:20'],
            'birth_date' => ['nullable', 'date', new MaxAge],
            'address' => ['nullable', 'string', 'max:255'],
            'address_addition' => ['nullable', 'string', 'max:255'],
            'city' => ['nullable', 'string', 'max:100'],
            'postal_code' => ['nullable', 'string', 'max:20'],
            'country' => ['nullable', 'string', 'max:100'],
            'joined_date' => ['required', 'date'],
            'notes' => ['nullable', 'string'],
            'emergency_contact_name' => ['nullable', 'string', 'max:255'],
            'emergency_contact_phone' => ['nullable', 'string', 'max:20'],
            'legal_guardian_member_id' => ['nullable', 'integer', 'exists:members,id'],
            'legal_guardian_first_name' => ['nullable', 'string', 'max:255'],
            'legal_guardian_last_name' => ['nullable', 'string', 'max:255'],
        ]);

        $member->update($validated);

        return redirect()->route('members.show', ['member' => $member->id])->with('success', 'Mitglied wurde erfolgreich aktualisiert.');
    }

    /**
     * Update member status with validation
     *
     * @param  Request  $request  The new status and an optional reason
     * @param  Member  $member  The member whose status changes
     * @return RedirectResponse|JsonResponse
     */
    public function updateStatus(Request $request, Member $member)
    {
        $this->authorize('update', $member);

        $validated = $request->validate([
            'status' => ['required', Rule::in(['active', 'inactive', 'paused', 'overdue', 'pending', 'extern'])],
            'reason' => ['nullable', 'string', 'max:500'],
            'previous_status' => ['nullable', 'string'], // For frontend validation
        ]);

        $newStatus = $validated['status'];
        $currentStatus = $member->status;

        // Use the model method for validation
        $blockReason = $member->getStatusChangeBlockReason($newStatus);

        if ($blockReason) {
            return back()->withErrors([
                'status' => $blockReason,
            ]);
        }

        // Additional check for an unchanged status
        if ($currentStatus === $newStatus) {
            return back()->withErrors([
                'status' => 'Status ist bereits '.$member->status_text,
            ]);
        }

        try {
            DB::beginTransaction();

            // Change the status
            $member->status = $newStatus;
            $member->save();

            // Record the status history
            MemberStatusHistory::recordChange(
                $member,
                $currentStatus,
                $newStatus,
                $validated['reason'] ?? null,
                [
                    'ip_address' => $request->ip(),
                    'user_agent' => $request->userAgent(),
                    'action_source' => 'manual_update',
                ]
            );

            // Additional actions depending on the status change
            $memberStatusService = app(MemberStatusService::class);
            $memberStatusService->handleStatusChangeActions($member, $currentStatus, $newStatus, Auth::user());

            DB::commit();

            return back()->with('success', 'Mitgliedsstatus wurde erfolgreich geändert.');

        } catch (Exception $e) {
            DB::rollBack();

            Log::error('Member status update failed', [
                'member_id' => $member->id,
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);

            return back()->withErrors([
                'status' => 'Fehler beim Ändern des Status. Bitte versuchen Sie es erneut.',
            ]);
        }
    }

    /**
     * Check whether a member number already exists in the current gym.
     * Soft-deleted members are ignored.
     *
     * @param  Request  $request  member_number and, in edit mode, member_id
     * @return JsonResponse
     */
    public function checkMemberNumber(Request $request)
    {
        try {
            $request->validate([
                'member_number' => [
                    'required',
                    'string',
                    'max:50',
                ],
                'member_id' => [
                    'nullable',
                    'integer',
                    'exists:members,id',
                ],
            ], [
                'member_number.required' => 'Mitgliedsnummer ist erforderlich',
                'member_number.string' => 'Mitgliedsnummer muss eine Zeichenkette sein',
                'member_number.max' => 'Mitgliedsnummer ist zu lang (maximal 50 Zeichen)',
            ]);

            // Determine the user's current gym
            $gym = auth()->user()->currentGym ?? auth()->user()->ownedGyms()->first();

            if (! $gym) {
                return response()->json([
                    'error' => 'Kein Fitnessstudio gefunden',
                ], 400);
            }

            $memberNumber = trim($request->member_number);
            $memberId = $request->member_id;

            // Check whether the member number already exists (non-deleted members only)
            // Exclude the current member if member_id is provided (for edit mode)
            $query = $gym->members()
                ->where('member_number', $memberNumber);

            if ($memberId) {
                $query->where('id', '!=', $memberId);
            }

            $existingMember = $query->first();

            if ($existingMember) {
                return response()->json([
                    'exists' => true,
                    'message' => 'Mitgliedsnummer ist bereits vergeben.',
                    'member_name' => $existingMember->full_name,
                    'member_id' => $existingMember->id,
                ], 200);
            }

            // No member with this number found - the number is available
            return response()->json([
                'exists' => false,
                'message' => 'Mitgliedsnummer ist verfügbar',
                'member_number' => $memberNumber,
            ], 200);

        } catch (ValidationException $e) {
            return response()->json([
                'message' => $e->validator->errors()->first('member_number'),
                'errors' => $e->validator->errors()->getMessages(),
                'error' => 'Validierungsfehler',
            ], 422);

        } catch (Exception $e) {
            Log::error('Member number check failed', [
                'member_number' => $request->member_number ?? 'unknown',
                'user_id' => auth()->id(),
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);

            return response()->json([
                'error' => 'Ein unerwarteter Fehler ist aufgetreten. Bitte versuchen Sie es erneut.',
                'debug' => app()->isLocal() ? $e->getMessage() : null,
            ], 500);
        }
    }

    /**
     * Check whether an email address already exists in the current gym.
     * Soft-deleted members are ignored.
     *
     * @param  Request  $request  email and, in edit mode, member_id
     * @return JsonResponse
     */
    public function checkEmail(Request $request)
    {
        try {
            $request->validate([
                'email' => [
                    'required',
                    'email:rfc,dns', // Stricter email validation
                    'indisposable',
                    'max:255',
                ],
            ], [
                'email.required' => 'E-Mail ist erforderlich',
                'email.email' => 'Bitte geben Sie eine gültige E-Mail-Adresse ein',
                'email.max' => 'E-Mail-Adresse ist zu lang (maximal 255 Zeichen)',
            ]);

            // Determine the user's current gym
            $gym = auth()->user()->currentGym ?? auth()->user()->ownedGyms()->first();

            if (! $gym) {
                return response()->json([
                    'error' => 'Kein Fitnessstudio gefunden',
                ], 400);
            }

            $email = trim(strtolower($request->email));

            // Check whether the email already exists (non-deleted members only)
            $existingMember = $gym->members()
                // No withTrashed(): deleted members are ignored
                ->whereRaw('LOWER(email) = ?', [$email])
                ->first();

            if ($existingMember) {
                $statusMessages = [
                    'active' => 'E-Mail-Adresse ist bereits für ein aktives Mitglied registriert.',
                    'inactive' => 'E-Mail-Adresse ist bereits für ein inaktives Mitglied registriert.',
                    'pending' => 'E-Mail-Adresse ist bereits für ein Mitglied mit ausstehender Aktivierung registriert.',
                    'paused' => 'E-Mail-Adresse ist bereits für ein pausiertes Mitglied registriert.',
                    'overdue' => 'E-Mail-Adresse ist bereits für ein Mitglied mit überfälligen Zahlungen registriert.',
                ];

                $message = $statusMessages[$existingMember->status] ?? 'E-Mail-Adresse ist bereits registriert.';

                return response()->json([
                    'exists' => true,
                    'message' => $message,
                    'member_status' => $existingMember->status,
                    'member_name' => $existingMember->full_name,
                    'member_id' => $existingMember->id,
                ], 200);
            }

            // No member with this email found - the email is available
            return response()->json([
                'exists' => false,
                'message' => 'E-Mail-Adresse ist verfügbar',
                'email' => $email,
            ], 200);

        } catch (ValidationException $e) {
            return response()->json([
                'message' => $e->validator->errors()->first('email'),
                'errors' => $e->validator->errors()->getMessages(),
                'error' => 'Validierungsfehler',
            ], 422);

        } catch (Exception $e) {
            Log::error('Email check failed', [
                'email' => $request->email ?? 'unknown',
                'user_id' => auth()->id(),
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);

            return response()->json([
                'error' => 'Ein unerwarteter Fehler ist aufgetreten. Bitte versuchen Sie es erneut.',
                'debug' => app()->isLocal() ? $e->getMessage() : null,
            ], 500);
        }
    }

    /**
     * Enhanced destroy method with validation
     *
     * @param  Member  $member  The member to delete
     * @param  NfcTagService  $nfcTags  Releases the member's NFC tags
     * @return RedirectResponse
     */
    public function destroy(Member $member, NfcTagService $nfcTags)
    {
        $this->authorize('delete', $member);

        // Check whether the member can be deleted
        if (! $member->canBeDeleted()) {
            $blockReason = $member->getDeleteBlockReason();

            return back()->withErrors([
                'delete' => $blockReason['reason'] ?? 'Mitglied kann nicht gelöscht werden.',
            ])->with('error_details', $blockReason);
        }

        $memberName = $member->full_name;

        try {
            DB::beginTransaction();

            /** @var User $user */
            $user = Auth::user();

            // Log deletion in history before soft delete
            MemberStatusHistory::create([
                'member_id' => $member->id,
                'old_status' => $member->status,
                'new_status' => 'deleted',
                'reason' => 'Mitglied gelöscht',
                'changed_by' => $user->id,
                'metadata' => [
                    'deleted_at' => now()->toISOString(),
                    'member_data' => $member->only(['member_number', 'email']),
                ],
            ]);

            // The soft delete keeps the access configuration, so the member's
            // NFC tags are released explicitly for reuse by other members.
            $nfcTags->releaseAll($member, $user);

            $member->delete();

            DB::commit();

            return redirect()->route('members.index')
                ->with('success', "Mitglied {$memberName} wurde erfolgreich gelöscht.");

        } catch (Exception $e) {
            DB::rollBack();

            Log::error('Member deletion failed', [
                'member_id' => $member->id,
                'error' => $e->getMessage(),
            ]);

            return back()->withErrors([
                'delete' => 'Fehler beim Löschen des Mitglieds.',
            ]);
        }
    }

    /**
     * Send welcome email to member
     *
     * @param  Member  $member  The recipient of the welcome email
     * @return RedirectResponse
     */
    public function sendWelcome(Member $member)
    {
        $this->authorize('update', $member);

        try {
            $contractPath = $member->getMembershipOverview()['paid']
                ->pluck('contract_file_path')
                ->filter()
                ->first();

            app(MemberService::class)->sendWelcomeEmail($member, $member->gym, $contractPath);

            return back()->with('success', 'E-Mail wurde erfolgreich versendet.');

        } catch (Exception $e) {
            Log::error('Failed to send welcome email to member', [
                'member_id' => $member->id,
                'member_email' => $member->email,
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);

            return back()->with('error', 'Fehler beim Versenden der E-Mail. Bitte versuchen Sie es erneut.');
        }
    }

    /**
     * Toggle age verification for a member
     *
     * @param  Member  $member  The member whose age verification is toggled
     * @return RedirectResponse
     */
    public function toggleAgeVerification(Member $member)
    {
        $this->authorize('update', $member);

        if ($member->age_verified) {
            $member->revokeAgeVerification();

            return back()->with('success', 'Altersverifizierung wurde entfernt.');
        } else {
            $member->verifyAge(auth()->id());

            return back()->with('success', 'Alter wurde verifiziert.');
        }
    }

    /**
     * Toggle guest access for a member
     *
     * @param  Member  $member  The member whose guest access is toggled
     * @return RedirectResponse
     */
    public function toggleGuestAccess(Member $member)
    {
        $this->authorize('update', $member);

        if ($member->guest_access) {
            $member->revokeGuestAccess();

            return back()->with('success', 'Gastzugang wurde entzogen.');
        } else {
            $member->grantGuestAccess(auth()->id());

            return back()->with('success', 'Gastzugang wurde gewährt.');
        }
    }

    /**
     * Check the member in or out manually from the member detail page.
     *
     * For studios without scanner hardware, and for the everyday case of a
     * member who forgot their phone at the counter. Direction is decided from
     * the member's open visit rather than sent by the client, so two staff
     * members acting at once cannot both open a check-in.
     *
     * Access rules are not evaluated here — see StaffCheckInService for why.
     *
     * @param  Member  $member  The member to check in or out
     * @param  StaffCheckInService  $checkinService  Opens or closes the visit
     * @return RedirectResponse
     */
    public function toggleCheckin(Member $member, StaffCheckInService $checkinService)
    {
        $this->authorize('update', $member);

        /** @var User $user */
        $user = Auth::user();

        // The visit belongs to the location the staff member is working at, not
        // to the member's home gym: the policy above already confirmed the two
        // are the same, but being explicit keeps a later cross-location change
        // from silently recording visits at the wrong gym.
        $gym = Gym::findOrFail($user->current_gym_id);

        $result = $checkinService->toggle($gym, $member, $user);

        return back()->with('success', $result['message']);
    }

    /**
     * One page of the member's check-in history, for the "Weitere laden" button
     * of the check-ins tab.
     *
     * @param  Member  $member  The member whose check-ins are listed
     * @return JsonResponse
     */
    public function checkIns(Member $member)
    {
        $this->authorize('view', $member);

        $checkIns = $member->checkIns()
            ->with('gym:id,name,display_name')
            ->latest()
            ->paginate(self::CHECKINS_PAGE_SIZE);

        // The rows carry the same shape the member page renders initially, so
        // the frontend can simply append them to its list.
        return response()->json([
            'data' => $checkIns->getCollection()->values(),
            'current_page' => $checkIns->currentPage(),
            'last_page' => $checkIns->lastPage(),
            'total' => $checkIns->total(),
            'has_more' => $checkIns->hasMorePages(),
        ]);
    }

    /**
     * Search for members (used for legal guardian selection)
     *
     * @param  Request  $request  search term and an optional exclude_id
     * @return JsonResponse
     */
    public function search(Request $request)
    {
        /** @var User $user */
        $user = Auth::user();

        $search = $request->get('search', '');
        $excludeId = $request->get('exclude_id');

        $query = Member::query()
            ->where('gym_id', $user->current_gym_id)
            ->where('status', 'active')
            ->select('id', 'first_name', 'last_name', 'member_number');

        if ($excludeId) {
            $query->where('id', '!=', $excludeId);
        }

        if ($search) {
            $search = mb_strtolower($search);
            $query->where(function ($q) use ($search) {
                $q->whereRaw('LOWER(first_name) like ?', ["%{$search}%"])
                    ->orWhereRaw('LOWER(last_name) like ?', ["%{$search}%"])
                    ->orWhereRaw('LOWER(member_number) like ?', ["%{$search}%"]);
            });
        }

        $members = $query->orderBy('last_name')->orderBy('first_name')->limit(10)->get();

        return response()->json([
            'members' => $members,
        ]);
    }

    /**
     * Store a new membership for an existing member
     *
     * @param  Request  $request  Plan, start date and optional billing anchor date
     * @param  Member  $member  The member receiving the membership
     * @return RedirectResponse
     */
    public function storeMembership(Request $request, Member $member)
    {
        $this->authorize('update', $member);

        /** @var Gym $gym */
        $gym = $member->gym;

        $validated = $request->validate([
            // Only plans of this member's gym are selectable, and free trial plans are
            // created implicitly by the free period logic - never chosen by hand.
            'membership_plan_id' => [
                'required',
                Rule::exists('membership_plans', 'id')
                    ->where('gym_id', $gym->id)
                    ->where('is_free_trial_plan', 0),
            ],
            'start_date' => ['required', 'date'],
            'allow_past_start_date' => ['nullable', 'boolean'],
            'billing_anchor_date' => ['nullable', 'date', 'after_or_equal:start_date'],
        ]);

        // Check if member has a default payment method
        $defaultPaymentMethod = $member->paymentMethods()
            ->where('is_default', true)
            ->first();

        if (! $defaultPaymentMethod) {
            return back()->withErrors([
                'membership' => 'Das Mitglied hat keine Standard-Zahlungsmethode hinterlegt. Bitte zuerst eine Zahlungsmethode anlegen.',
            ]);
        }

        $membershipPlan = MembershipPlan::where('id', $validated['membership_plan_id'])
            ->where('gym_id', $gym->id)
            ->firstOrFail();

        try {
            DB::beginTransaction();

            // Calculate end date based on commitment months
            $startDate = Carbon::parse($validated['start_date']);
            $endDate = $membershipPlan->commitment_months > 0
                ? $startDate->copy()->addMonths($membershipPlan->commitment_months)->subDay()
                : null;

            // Create the new membership
            $membership = Membership::create([
                'member_id' => $member->id,
                'membership_plan_id' => $membershipPlan->id,
                'start_date' => $validated['start_date'],
                'end_date' => $endDate,
                'status' => 'pending',
            ]);

            // Create payments using PaymentService (same logic as Members/Create)
            $paymentService = app(PaymentService::class);

            // Create setup fee payment if applicable
            $paymentService->createSetupFeePayment($member, $membership, $defaultPaymentMethod);

            // Create pending payment for the membership
            $billingAnchorDate = ! empty($validated['billing_anchor_date'])
                ? Carbon::parse($validated['billing_anchor_date'])
                : null;
            $paymentService->createPendingPayment($member, $membership, $defaultPaymentMethod, $billingAnchorDate);

            // The membership now governs the access period, so a standing guest access
            // would silently keep granting unlimited entry beyond it.
            $guestAccessRevoked = $member->hasGuestAccess();
            if ($guestAccessRevoked) {
                $member->revokeGuestAccess();
            }

            DB::commit();

            // The contract is generated only when the membership is activated (MembershipActivated event)

            return back()->with('success', $guestAccessRevoked
                ? 'Mitgliedschaft wurde erfolgreich erstellt. Der Gastzugang wurde entzogen.'
                : 'Mitgliedschaft wurde erfolgreich erstellt.');

        } catch (Exception $e) {
            DB::rollBack();

            Log::error('Failed to create membership for member', [
                'member_id' => $member->id,
                'membership_plan_id' => $validated['membership_plan_id'],
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);

            return back()->withErrors([
                'membership' => 'Fehler beim Erstellen der Mitgliedschaft: '.$e->getMessage(),
            ]);
        }
    }
}
