<?php

declare(strict_types=1);

namespace App\Http\Controllers\Storefront;

use App\Domain\Affiliates\Models\Affiliate;
use App\Domain\Affiliates\Models\AffiliateCommission;
use App\Domain\Affiliates\Models\AffiliateWithdrawal;
use App\Domain\Affiliates\Services\AffiliateCouponService;
use App\Domain\Affiliates\Services\AffiliateReferralDiscountService;
use App\Http\Controllers\Controller;
use App\Models\Category;
use App\Models\Customer;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class AffiliateController extends Controller
{
    public function __construct(
        private readonly AffiliateCouponService $couponService,
        private readonly AffiliateReferralDiscountService $referralDiscountService,
    ) {
    }

    public function program(): Response
    {
        $affiliate = Auth::guard('affiliate')->user();
        $customer = Auth::guard('customer')->user();

        $matchingAffiliate = $affiliate ?? ($customer
            ? Affiliate::query()->where('email', $customer->email)->first()
            : null);

        $categories = Category::query()
            ->where('is_active', true)
            ->withCount(['products as active_products_count' => fn ($query) => $query->where('is_active', true)])
            ->whereHas('products', fn ($query) => $query->where('is_active', true))
            ->with(['products' => fn ($query) => $query->where('is_active', true)->with('images')->limit(1)])
            ->orderByDesc('active_products_count')
            ->limit(6)
            ->get()
            ->map(function (Category $category): array {
                $path = $category->hero_image
                    ?: $category->image
                    ?: $category->products->first()?->images->first()?->url;
                $image = $path
                    ? (str_starts_with($path, 'http://') || str_starts_with($path, 'https://') ? $path : url(Storage::url($path)))
                    : null;

                return [
                    'name' => $category->translatedValue('name', app()->getLocale()),
                    'href' => '/categories/' . rawurlencode((string) $category->slug),
                    'image' => $image,
                ];
            })
            ->values();
        $heroCategory = $categories->first(fn (array $category): bool => filled($category['image']));

        return Inertia::render('Affiliate/Program', [
            'categories' => $categories,
            'heroImage' => $heroCategory['image'] ?? null,
            'joinUrl' => $matchingAffiliate
                ? ($affiliate ? route('affiliate.dashboard') : route('filament.affiliate.auth.login'))
                : ($customer ? route('affiliate.apply') : route('affiliate.signup')),
            'joinLabel' => $affiliate ? 'Open affiliate portal' : ($matchingAffiliate ? 'Affiliate log in' : 'Become an affiliate'),
            'isAffiliate' => (bool) $affiliate,
            'hasAffiliateAccount' => (bool) $matchingAffiliate,
            'affiliateLoginUrl' => route('filament.affiliate.auth.login'),
            'canonicalUrl' => route('affiliate.program'),
        ]);
    }

    public function signupForm(): Response|RedirectResponse
    {
        if (Auth::guard('affiliate')->check()) {
            return redirect()->route('affiliate.dashboard');
        }

        return $this->renderSignupForm();
    }

    public function applicationForm(Request $request): Response|RedirectResponse
    {
        if (Auth::guard('affiliate')->check()) {
            return redirect()->route('affiliate.dashboard');
        }

        /** @var Customer $customer */
        $customer = $request->user('customer');
        if (Affiliate::query()->where('email', $customer->email)->exists()) {
            return redirect()->route('filament.affiliate.auth.login');
        }

        return $this->renderSignupForm($customer);
    }

    public function signup(Request $request): RedirectResponse
    {
        if (Auth::guard('affiliate')->check()) {
            return redirect()->route('affiliate.dashboard');
        }

        if ($request->user('customer')) {
            return redirect()->route('affiliate.apply');
        }

        $validator = Validator::make($request->all(), [
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'string', 'email', 'max:255', Rule::unique('affiliates', 'email')],
            'password' => ['required', 'string', 'min:8', 'confirmed'],
            'agree_terms' => ['required', 'accepted'],
        ]);
        if ($validator->fails()) {
            return redirect()->back()->withErrors($validator)->withInput();
        }
        $validated = $validator->validated();

        if (Customer::query()->where('email', $validated['email'])->exists()) {
            return redirect()->back()->withErrors([
                'email' => 'This email belongs to a customer account. Sign in to apply without creating another account.',
            ])->withInput();
        }

        $affiliate = $this->createAffiliateProfile(
            $validated['name'],
            $validated['email'],
            Hash::make($validated['password']),
        );

        Auth::guard('affiliate')->login($affiliate);

        return redirect()->route('affiliate.dashboard')->with('status', 'affiliate_application_submitted');
    }

    public function apply(Request $request): RedirectResponse
    {
        if (Auth::guard('affiliate')->check()) {
            return redirect()->route('affiliate.dashboard');
        }

        /** @var Customer $customer */
        $customer = $request->user('customer');
        if (Affiliate::query()->where('email', $customer->email)->exists()) {
            return redirect()->route('filament.affiliate.auth.login');
        }

        $rules = ['agree_terms' => ['required', 'accepted']];
        if (! filled($customer->getAuthPassword())) {
            $rules['password'] = ['required', 'string', 'min:8', 'confirmed'];
        }
        $validator = Validator::make($request->all(), $rules);
        if ($validator->fails()) {
            return redirect()->back()->withErrors($validator)->withInput();
        }
        $validated = $validator->validated();
        $password = filled($customer->getAuthPassword())
            ? $customer->getAuthPassword()
            : Hash::make($validated['password']);

        $affiliate = $this->createAffiliateProfile($customer->name, $customer->email, $password);

        Auth::guard('affiliate')->login($affiliate);

        return redirect()->route('affiliate.dashboard')->with('status', 'affiliate_application_submitted');
    }

    private function renderSignupForm(?Customer $customer = null): Response
    {
        return Inertia::render('Affiliate/Signup', [
            'existingCustomer' => $customer ? [
                'name' => $customer->name,
                'email' => $customer->email,
            ] : null,
            'requiresPortalPassword' => $customer !== null && ! filled($customer->getAuthPassword()),
            'affiliateLoginUrl' => route('filament.affiliate.auth.login'),
        ]);
    }

    private function createAffiliateProfile(string $name, string $email, string $password): Affiliate
    {
        return DB::transaction(function () use ($name, $email, $password): Affiliate {
            $affiliate = Affiliate::create([
                'name' => $name,
                'email' => $email,
                'password' => $password,
                'status' => 'pending',
                'commission_rate' => config('affiliate.default_commission_rate', 0.10),
                'balance_pending' => 0,
                'balance_available' => 0,
                'total_earned' => 0,
            ]);

            $this->couponService->createStandardAffiliateCoupon($affiliate);

            return $affiliate;
        });
    }

    public function dashboard(): Response
    {
        /** @var Affiliate $affiliate */
        $affiliate = Auth::guard('affiliate')->user();

        $stats = [
            'total_commissions' => (clone $affiliate->commissions())->sum('commission_amount'),
            'pending_commissions' => (clone $affiliate->commissions())->where('status', 'pending')->count(),
            'approved_commissions' => (clone $affiliate->commissions())->where('status', 'approved')->count(),
            'total_withdrawn' => (clone $affiliate->withdrawals())->where('status', 'processed')->sum('amount'),
            'referral_count' => $affiliate->referrals()->count(),
            'converted_referrals' => $affiliate->referrals()->whereNotNull('user_id')->count(),
        ];

        $recentCommissions = $affiliate->commissions()
            ->with(['order', 'orderItem'])
            ->latest()
            ->limit(10)
            ->get();

        $chartMonths = collect(range(5, 0))->map(function ($i) use ($affiliate) {
            $date = now()->subMonths($i);
            $monthlyCommissions = (clone $affiliate->commissions())
                ->whereYear('created_at', $date->year)
                ->whereMonth('created_at', $date->month)
                ->whereIn('status', ['approved', 'paid'])
                ->sum('commission_amount');

            return [
                'month' => $date->format('M Y'),
                'earnings' => round((float) $monthlyCommissions, 2),
            ];
        });

        $coupon = $this->couponService->findOrCreateReferralCoupon($affiliate);

        return Inertia::render('Affiliate/Dashboard', [
            'affiliate' => $affiliate->only([
                'name', 'email', 'referral_code', 'commission_rate',
                'balance_pending', 'balance_available', 'total_earned', 'status',
            ]),
            'referral_link' => url('/?ref=' . $affiliate->referral_code),
            'referral_coupon' => $coupon->only(['code', 'type', 'amount', 'description']),
            'stats' => $stats,
            'chart_data' => $chartMonths,
            'recent_commissions' => $recentCommissions->map(fn ($c) => [
                'id' => $c->id,
                'order_number' => $c->order?->number,
                'commission_amount' => $c->commission_amount,
                'commission_rate' => $c->commission_rate,
                'status' => $c->status,
                'created_at' => $c->created_at->format('Y-m-d'),
            ]),
            'min_withdrawal' => config('affiliate.minimum_withdrawal', 50),
        ]);
    }

    public function requestWithdrawal(Request $request): RedirectResponse
    {
        /** @var Affiliate $affiliate */
        $affiliate = Auth::guard('affiliate')->user();

        $validated = $request->validate([
            'amount' => [
                'required',
                'numeric',
                'min:' . config('affiliate.minimum_withdrawal', 50),
                'max:' . ($affiliate->balance_available ?? 0),
            ],
        ]);

        AffiliateWithdrawal::create([
            'affiliate_id' => $affiliate->id,
            'amount' => $validated['amount'],
            'status' => 'pending',
        ]);

        return back()->with('success', 'Withdrawal request submitted successfully.');
    }
}
