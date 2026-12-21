<?php

namespace App\Http\Controllers;

use App\Models\CompanyProfile;
use App\Models\User;
use App\Support\Totp;
use BaconQrCode\Renderer\Image\SvgImageBackEnd;
use BaconQrCode\Renderer\ImageRenderer;
use BaconQrCode\Renderer\RendererStyle\RendererStyle;
use BaconQrCode\Writer;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * Two-factor login, managed by each user on their profile:
 *   setup (password) → scan the QR code → confirm with a code → recovery codes
 * An administrator can switch it off for a user who lost their phone.
 */
class TwoFactorController extends Controller
{
    public function status(Request $request)
    {
        $u = $request->user();

        return response()->json(['enabled' => $u->hasTwoFactor(), 'pending' => ! $u->hasTwoFactor() && $u->two_factor_secret !== null,
            'recovery_codes_left' => count($u->two_factor_recovery_codes ?? [])]);
    }

    /** Start (or restart) enrolment: a new secret, not active until confirmed. */
    public function setup(Request $request)
    {
        $u = $request->user();
        if ($error = $this->checkPassword($request, $u)) {
            return $error;
        }
        if ($u->hasTwoFactor()) {
            return response()->json(['detail' => 'Two-factor login is already on. Turn it off first to change phones.'], 409);
        }
        $secret = Totp::newSecret();
        $u->forceFill(['two_factor_secret' => $secret, 'two_factor_confirmed_at' => null, 'two_factor_recovery_codes' => null, 'two_factor_last_step' => null])->save();
        $issuer = CompanyProfile::current()->trade_name ?: CompanyProfile::current()->legal_name ?: config('app.name');
        $uri = Totp::uri($secret, $u->email, (string) $issuer);
        $svg = (new Writer(new ImageRenderer(new RendererStyle(200, 1), new SvgImageBackEnd)))->writeString($uri);

        return response()->json(['secret' => $secret, 'uri' => $uri, 'qr_svg' => $svg]);
    }

    /** Turn it on, once a code from the app proves the phone has the secret. */
    public function confirm(Request $request)
    {
        $u = $request->user();
        $code = (string) $request->validate(['code' => ['required', 'string', 'max:10']])['code'];
        if ($u->hasTwoFactor() || ! $u->two_factor_secret) {
            return response()->json(['detail' => 'Start the setup first.'], 409);
        }
        $step = Totp::verify($u->two_factor_secret, $code);
        if ($step === null) {
            return response()->json(['detail' => 'This code is not valid. Check the time on your phone and try again.'], 422);
        }
        $codes = $this->newRecoveryCodes();
        $u->forceFill(['two_factor_confirmed_at' => now(), 'two_factor_last_step' => $step,
            'two_factor_recovery_codes' => array_map(fn ($c) => Hash::make($c), $codes)])->save();

        return response()->json(['enabled' => true, 'recovery_codes' => $codes]);
    }

    public function recoveryCodes(Request $request)
    {
        $u = $request->user();
        if ($error = $this->checkPassword($request, $u)) {
            return $error;
        }
        if (! $u->hasTwoFactor()) {
            return response()->json(['detail' => 'Two-factor login is off.'], 409);
        }
        $codes = $this->newRecoveryCodes();
        $u->forceFill(['two_factor_recovery_codes' => array_map(fn ($c) => Hash::make($c), $codes)])->save();

        return response()->json(['recovery_codes' => $codes]);
    }

    public function disable(Request $request)
    {
        $u = $request->user();
        if ($error = $this->checkPassword($request, $u)) {
            return $error;
        }
        $u->clearTwoFactor();

        return response()->json(['enabled' => false]);
    }

    /** Admin: for a user who lost their phone and their recovery codes. */
    public function reset(User $user)
    {
        $user->clearTwoFactor();

        return response()->json(['detail' => 'Two-factor login turned off for this user.']);
    }

    private function checkPassword(Request $request, User $u)
    {
        $password = (string) $request->validate(['password' => ['required', 'string']])['password'];

        return Hash::check($password, $u->password) ? null : response()->json(['detail' => 'The password is incorrect.'], 422);
    }

    /** @return string[] 8 codes like 4F7K-9QXA, shown to the user once */
    private function newRecoveryCodes(): array
    {
        return array_map(fn () => Str::upper(Str::random(4).'-'.Str::random(4)), range(1, 8));
    }
}
