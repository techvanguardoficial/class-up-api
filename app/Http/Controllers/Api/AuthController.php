<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use App\Models\User;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use App\Models\School;
use App\Models\Guardian;
use App\Models\SchoolInvite;
use Illuminate\Auth\Events\Verified;
use Illuminate\Foundation\Auth\EmailVerificationRequest;

class AuthController extends Controller
{
    /**
     * Cadastro por convite.
     *
     * Nao existe mais criacao publica de escola com papel de admin: o papel
     * vem do convite (SchoolInvite), e o codigo da propria escola continua
     * valendo como convite de responsavel. A primeira escola de uma
     * instalacao nasce pelo comando artisan school:create.
     */
    public function register(Request $request)
    {
        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'last_name' => 'required|string|max:255',
            'email' => 'required|string|email|max:255|unique:users',
            'phone' => 'required|string|max:20',
            'password' => 'required|string|confirmed|min:8',
            'invite_code' => 'required|string|max:40',
        ]);

        [$school, $role, $invite] = $this->resolveInvite($validated['invite_code'], $validated['email']);

        $user = DB::transaction(function () use ($validated, $school, $role, $invite) {
            $user = User::create([
                'name' => $validated['name'],
                'last_name' => $validated['last_name'],
                'email' => $validated['email'],
                'password' => Hash::make($validated['password']),
                'role' => $role,
                'school_id' => $school->id,
            ]);

            if ($role !== 'admin') {
                Guardian::withoutGlobalScopes()->create([
                    'user_id' => $user->id,
                    'school_id' => $school->id,
                    'name' => trim($validated['name'] . ' ' . $validated['last_name']),
                    'phone' => preg_replace('/\D+/', '', $validated['phone']),
                ]);
            }

            $invite?->markUsed();

            return $user;
        });

        // O acesso aos recursos fica bloqueado (409) ate confirmar o e-mail.
        $user->sendEmailVerificationNotification();

        $token = $user->createToken('auth_token')->plainTextToken;

        return response()->json([
            'token' => $token,
            'user' => $user->load('school'),
            'email_verified' => false,
            'message' => 'Cadastro criado. Confirme o e-mail para liberar o acesso.',
        ], 201);
    }

    /**
     * Resolve o convite informado: SchoolInvite ou o codigo da escola.
     *
     * @return array{0: \App\Models\School, 1: string, 2: ?SchoolInvite}
     */
    private function resolveInvite(string $code, string $email): array
    {
        $invite = SchoolInvite::withoutGlobalScopes()
            ->where('code', $code)
            ->usable()
            ->first();

        if ($invite && $invite->matchesEmail($email)) {
            $school = School::find($invite->school_id);

            if ($school) {
                return [$school, $invite->role, $invite];
            }
        }

        // Compatibilidade: o codigo da escola convida responsaveis.
        $school = School::where('invite_code', $code)->first();

        if (! $school) {
            throw ValidationException::withMessages([
                'invite_code' => ['Codigo de convite invalido ou expirado.'],
            ]);
        }

        return [$school, 'user', null];
    }

    /**
     * Confirma o e-mail a partir do link assinado e volta para o frontend.
     */
    public function verifyEmail(EmailVerificationRequest $request)
    {
        if (! $request->user()->hasVerifiedEmail()) {
            $request->user()->markEmailAsVerified();
            event(new Verified($request->user()));
        }

        return redirect(config('app.frontend_url') . '/?email_verified=1');
    }

    /**
     * Reenvia o e-mail de confirmacao.
     */
    public function resendVerificationEmail(Request $request)
    {
        if ($request->user()->hasVerifiedEmail()) {
            return response()->json(['message' => 'E-mail ja confirmado.']);
        }

        $request->user()->sendEmailVerificationNotification();

        return response()->json(['message' => 'E-mail de confirmacao reenviado.']);
    }

    public function login(Request $request)
    {
        $request->validate([
            'email' => 'required|email',
            'password' => 'required',
        ]);

        $user = User::where('email', $request->email)->first();

        if (!$user || !Hash::check($request->password, $user->password)) {
            throw ValidationException::withMessages([
                'email' => ['As credenciais fornecidas estão incorretas.'],
            ]);
        }

        $token = $user->createToken('auth_token')->plainTextToken;

        return response()->json(['token' => $token, 'user' => $user->load('school')], 200);
    }

    public function logout(Request $request)
    {
        $request->user()->currentAccessToken()->delete();
        return response()->json(['message' => 'Logout realizado com sucesso.']);
    }

    public function changePassword(Request $request)
    {
        $request->validate([
            'current_password' => 'required',
            'new_password' => 'required|string|min:8|confirmed|different:current_password',
        ]);

        $user = $request->user();

        if (!Hash::check($request->current_password, $user->password)) {
            throw ValidationException::withMessages([
                'current_password' => ['A senha atual está incorreta.'],
            ]);
        }

        $user->update([
            'password' => Hash::make($request->new_password),
        ]);

        return response()->json(['message' => 'Senha alterada com sucesso.']);
    }

    public function me(Request $request)
    {
        $user = $request->user()->load(['school', 'subscription.plan']);

        $currentPlan = null;
        $subscription = $user->subscription;

        if ($subscription) {
            $currentPlan = [
                'id' => $subscription->plan->id,
                'name' => $subscription->plan->name,
                'description' => $subscription->plan->description,
                'price' => $subscription->plan->price,
                'billing_cycle' => $subscription->plan->billing_cycle,
                'status' => $subscription->status,
                'is_trial' => $subscription->isTrial(),
                'is_expired' => $subscription->isExpired(),
                'expires_at' => $subscription->ends_at,
                'trial_ends_at' => $subscription->trial_ends_at,
            ];
        }

        return response()->json(array_merge($user->toArray(), ['currentPlan' => $currentPlan]));
    }

    public function forgotPassword(Request $request)
    {
        $request->validate([
            'email' => 'required|email|exists:users,email',
        ]);

        $status = Password::broker()->sendResetLink(
            $request->only('email')
        );

        return $status === Password::RESET_LINK_SENT
            ? response()->json(['message' => 'Link de recuperação enviado com sucesso.'])
            : response()->json(['message' => 'Não foi possível enviar o link de recuperação.', 'status' => $status], 400);
    }
    public function resetPassword(Request $request)
    {
        $request->validate([
            'token' => 'required',
            'email' => 'required|email',
            'password' => 'required|string|min:8|confirmed',
        ]);

        $status = Password::broker()->reset(
            $request->only('email', 'password', 'password_confirmation', 'token'),
            function ($user, $password) {
            $user->forceFill([
                'password' => Hash::make($password)
            ])->setRememberToken(\Illuminate\Support\Str::random(60));

            $user->save();

            event(new \Illuminate\Auth\Events\PasswordReset($user));
        }
        );

        return $status === Password::PASSWORD_RESET
            ? response()->json(['message' => 'Sua senha foi redefinida com sucesso!'])
            : response()->json(['message' => 'Não foi possível redefinir sua senha.', 'status' => $status], 400);
    }
}