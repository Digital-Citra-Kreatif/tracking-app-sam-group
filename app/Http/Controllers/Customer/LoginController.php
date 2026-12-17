<?php

/**
 * File: app/Http/Controllers/Customer/LoginController.php
 * Responsibility: Passwordless (one-time password) login for the customer portal.
 * What it does:
 * - Shows the email form, sends a one-time password to a registered customer
 *   account, then shows the verify screen for the code.
 * - Verification uses App\Support\Otp\ConfigurableAttemptOtp, which enforces the
 *   signed URL, session lock, expiry, one-time use and a configurable attempt cap.
 * - Failures render as friendly messages on the form instead of a raw 403.
 * - otpz allows one code per minute (3 per 5 and 5 per 30 minutes). When that
 *   limit trips while the code this browser requested is still valid (a double
 *   click), the customer continues to that code's screen; otherwise the error
 *   says how long to wait and to check the Spam folder.
 * - A cache-backed rate limiter (OTPZ_MAX_ATTEMPTS, default 8) limits how often
 *   codes may be guessed from one IP, across codes. It is cleared on success and
 *   deliberately NOT cleared when a new code is requested, so requesting more
 *   codes cannot be used to reset it.
 * How to use: routes customer.login / customer.login.send / customer.verify.
 * How to extend: add SMS delivery by customising otpz's mailable/channel.
 */

namespace App\Http\Controllers\Customer;

use App\Models\User;
use App\Support\Otp\ConfigurableAttemptOtp;
use BenBjurstrom\Otpz\Actions\SendOtp;
use BenBjurstrom\Otpz\Enums\OtpStatus;
use BenBjurstrom\Otpz\Exceptions\OtpAttemptException;
use BenBjurstrom\Otpz\Exceptions\OtpThrottleException;
use BenBjurstrom\Otpz\Models\Otp;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Illuminate\View\View;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;

class LoginController
{
    public function showLogin(): View
    {
        return view('customer.login');
    }

    /**
     * Send a one-time password and continue to the signed verify screen.
     *
     * When otpz's send limit trips because this browser already requested a
     * code that is still valid (a double click, a resubmitted form), the
     * customer continues to that code's screen instead of seeing an error.
     */
    public function send(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'email' => ['required', 'string', 'email', 'max:255'],
        ]);

        $userId = User::query()->where('email', $data['email'])->value('id');
        $codeRequest = $this->rememberCodeRequest($request, $userId);

        try {
            $otp = app(SendOtp::class)->handle($data['email']);
        } catch (OtpThrottleException) {
            $pendingOtp = $this->pendingOtpFromThisBrowser($request, $userId, $codeRequest);

            if ($pendingOtp) {
                $validUntil = $pendingOtp->created_at->copy()->addMinutes($this->expirationMinutes());

                return $this->verifyRedirect($request, $pendingOtp->getKey())->with(
                    'status',
                    'We already sent a code to your email. Enter it below; it is valid until '.$validUntil->format('H:i T').'.',
                );
            }

            return back()
                ->withErrors(['email' => 'Too many codes requested. Please wait '.$this->waitUntilNextCode($userId)
                    .' before requesting another one, and check your inbox (including the Spam or Promotions folder) for the latest code we sent.'])
                ->onlyInput('email');
        } catch (TransportExceptionInterface $exception) {
            // A mail provider outage (e.g. Mailgun 401) must never 500 the
            // login screen; the real error goes to the log for the admin.
            Log::error('OTP email failed to send.', [
                'email' => $data['email'],
                'error' => $exception->getMessage(),
            ]);

            // On local (or under phpunit) with the expose flag the OTP record
            // already exists (it is created before the mail is sent), so
            // continue to the verify screen where the code is shown anyway.
            if (config('otpz.expose_in_dev') && in_array(app()->environment(), ['local', 'testing'], true)) {
                $otp = Otp::query()
                    ->where('user_id', $userId)
                    ->latest('id')
                    ->first();

                if ($otp) {
                    return $this->verifyRedirect($request, $otp->getKey());
                }
            }

            return back()
                ->withErrors(['email' => 'There is a problem in the OTP system, please contact admin.'])
                ->onlyInput('email');
        }

        return $this->verifyRedirect($request, $otp->getKey());
    }

    /**
     * Remembers, for one code lifetime, when this browser session first asked
     * for a code for this account and which code was active at that moment. It
     * is stored before the slow mail send, so the second request of a double
     * click already finds it.
     *
     * @return array{at: int, active: string|null}|null
     */
    private function rememberCodeRequest(Request $request, int|string|null $userId): ?array
    {
        if (! $userId) {
            return null;
        }

        $key = 'customer-login-request|'.$request->session()->getId().'|'.$userId;
        $codeRequest = [
            'at' => now()->getTimestamp(),
            'active' => Otp::query()->where('user_id', $userId)->where('status', OtpStatus::ACTIVE)->value('id'),
        ];

        Cache::add($key, $codeRequest, now()->addMinutes($this->expirationMinutes()));

        return Cache::get($key, $codeRequest);
    }

    /**
     * The code this browser is waiting for: the account's active, unexpired
     * code, requested from this IP after this session first asked and not the
     * one that was already active then. Any other browser gets the wait-time
     * message instead, which keeps otpz's rule that a code is entered in the
     * session that requested it.
     *
     * @param  array{at: int, active: string|null}|null  $codeRequest
     */
    private function pendingOtpFromThisBrowser(Request $request, int|string|null $userId, ?array $codeRequest): ?Otp
    {
        if (! $userId || ! $codeRequest) {
            return null;
        }

        return Otp::query()
            ->where('user_id', $userId)
            ->where('status', OtpStatus::ACTIVE)
            ->where('ip_address', $request->ip())
            ->where('created_at', '>=', now()->setTimestamp($codeRequest['at']))
            ->where('created_at', '>', now()->subMinutes($this->expirationMinutes()))
            ->when($codeRequest['active'], fn ($query, $activeId) => $query->whereKeyNot($activeId))
            ->latest()
            ->first();
    }

    /**
     * How long until otpz's send limits (config otpz.limits, enforced by
     * BenBjurstrom\Otpz\Actions\CreateOtp::throttle()) allow another code,
     * as "45 seconds" or "10 minutes". Like the limit itself it only counts
     * codes that were not used to sign in, so it can be longer than otpz's own
     * estimate, which also starts from used codes.
     */
    private function waitUntilNextCode(int|string|null $userId): string
    {
        $seconds = 0;

        foreach ($userId ? config('otpz.limits', []) : [] as $limit) {
            $counted = Otp::query()
                ->where('user_id', $userId)
                ->where('status', '!=', OtpStatus::USED)
                ->where('created_at', '>=', now()->subMinutes($limit['minutes']))
                ->oldest()
                ->get(['created_at'])
                ->pluck('created_at')
                ->values();

            if ($counted->count() < $limit['limit']) {
                continue;
            }

            // Below the limit again once this code (and every older one) has left the window.
            $availableAt = $counted[$counted->count() - $limit['limit']]->copy()->addMinutes($limit['minutes']);
            $seconds = max($seconds, (int) ceil(now()->diffInSeconds($availableAt, false)));
        }

        $seconds = $seconds > 0 ? $seconds : 60;

        if ($seconds <= 60) {
            return $seconds.' '.Str::plural('second', $seconds);
        }

        $minutes = (int) ceil($seconds / 60);

        return $minutes.' '.Str::plural('minute', $minutes);
    }

    private function expirationMinutes(): int
    {
        return (int) config('otpz.expiration', 5);
    }

    /**
     * The signed verify link. It stays valid a little longer than the code
     * itself, so a stale code reports "expired" instead of an
     * invalid-signature error.
     */
    private function verifyRedirect(Request $request, int|string $otpId): RedirectResponse
    {
        return redirect(URL::temporarySignedRoute('customer.verify', now()->addMinutes(
            (int) config('otpz.expiration', 5) + 10,
        ), [
            'otp' => $otpId,
            'sessionId' => $request->session()->getId(),
        ]));
    }

    /**
     * The screen where the customer types the code. The signature is checked here
     * (rather than by the `signed` middleware) so an expired link shows a friendly
     * message on the login form.
     */
    public function showVerify(Request $request, string $otp): View|RedirectResponse
    {
        if (! $request->hasValidSignature()) {
            return redirect()
                ->route('customer.login')
                ->withErrors(['email' => 'That sign-in link is no longer valid. Please request a new code.']);
        }

        return view('customer.verify', [
            'otp' => $otp,
            'sessionId' => (string) $request->query('sessionId', ''),
            'devCode' => config('otpz.expose_in_dev') ? $request->session()->get('otpz_dev_code') : null,
        ]);
    }

    /**
     * Verify the code and start the session.
     */
    public function verify(Request $request, string $otp): RedirectResponse
    {
        $data = $request->validate([
            'code' => ['required', 'string'],
            'sessionId' => ['required', 'string'],
        ]);

        $throttleKey = $this->throttleKey($request);
        $maxAttempts = (int) config('otpz.max_attempts', 8);

        if (RateLimiter::tooManyAttempts($throttleKey, $maxAttempts)) {
            return back()->withErrors([
                'code' => 'Too many incorrect codes. Please try again in '
                    .RateLimiter::availableIn($throttleKey).' seconds.',
            ]);
        }

        try {
            $record = app(ConfigurableAttemptOtp::class)->handle($otp, $data['code'], $data['sessionId']);
        } catch (OtpAttemptException $exception) {
            RateLimiter::hit($throttleKey, $this->decaySeconds());

            return back()->withErrors(['code' => $exception->getMessage()]);
        }

        RateLimiter::clear($throttleKey);

        /** @var User|null $user */
        $user = $record->user;

        if (! $user || $user->trashed() || ! $user->is_active) {
            return redirect()
                ->route('customer.login')
                ->withErrors(['email' => 'This account is no longer active.']);
        }

        Auth::login($user, (bool) $record->remember);
        $request->session()->regenerate();
        $request->session()->forget('otpz_dev_code');

        return redirect()->intended(route('customer.dashboard'));
    }

    /**
     * One bucket per IP: guessing codes for many different OTP ids still counts.
     */
    private function throttleKey(Request $request): string
    {
        return 'otp-verify|'.$request->ip();
    }

    private function decaySeconds(): int
    {
        return max(1, (int) config('otpz.attempt_decay_minutes', 10)) * 60;
    }
}
