<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use App\Models\User;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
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
    /**
     * Cadastro.
     *
     * Dois caminhos, ambos exigindo confirmacao de e-mail antes de liberar
     * os recursos:
     *   - auto-cadastro da escola (school_name + school_type_id): cria a
     *     escola e seu admin, que e o funil de teste gratuito do produto;
     *   - convite (invite_code): entra em escola existente com o papel do
     *     convite, ou como responsavel pelo codigo da propria escola.
     */
    public function register(Request $request)
    {
        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'last_name' => 'required|string|max:255',
            'email' => 'required|string|email|max:255|unique:users',
            'phone' => 'required|string|max:20',
            'password' => 'required|string|confirmed|min:8',

            // Auto-cadastro de escola
            'school_name' => 'required_without:invite_code|string|max:255',
            'school_type_id' => 'nullable|exists:school_types,id',

            // Entrada por convite
            'invite_code' => 'required_without:school_name|string|max:40',
        ]);

        $invite = null;

        if (! empty($validated['invite_code'])) {
            [$school, $role, $invite] = $this->resolveInvite($validated['invite_code'], $validated['email']);
            $createSchool = null;
        } else {
            $school = null;
            $role = 'admin';
            $createSchool = $validated;
        }

        $user = DB::transaction(function () use ($validated, $school, $role, $invite, $createSchool) {
            $user = User::create([
                'name' => $validated['name'],
                'last_name' => $validated['last_name'],
                'email' => $validated['email'],
                'password' => Hash::make($validated['password']),
                'role' => $role,
            ]);

            if ($createSchool) {
                $school = School::create([
                    'name' => $createSchool['school_name'],
                    'phone' => $this->onlyDigits($createSchool['phone']),
                    'school_type_id' => $createSchool['school_type_id'] ?? null,
                    'owner_id' => $user->id,
                    'slug' => School::uniqueSlug($createSchool['school_name']),
                    'invite_code' => School::uniqueInviteCode(),
                    'active' => true,
                ]);
            }

            $user->update(['school_id' => $school->id]);

            if ($role !== 'admin') {
                Guardian::withoutGlobalScopes()->create([
                    'user_id' => $user->id,
                    'school_id' => $school->id,
                    'name' => trim($validated['name'] . ' ' . $validated['last_name']),
                    'phone' => $this->onlyDigits($validated['phone']),
                ]);
            }

            $invite?->markUsed();

            return $user->fresh();
        });

        // O acesso aos recursos fica bloqueado ate confirmar o e-mail.
        // Falha no envio (SMTP fora, log sem permissao) nao pode derrubar um
        // cadastro que ja foi gravado: o usuario reenvia depois.
        if (config('auth.require_email_verification')) {
            try {
                $user->sendEmailVerificationNotification();
            } catch (\Throwable $e) {
                Log::error('Falha ao enviar e-mail de verificacao', [
                    'user_id' => $user->id,
                    'message' => $e->getMessage(),
                ]);
            }
        }

        $token = $user->createToken('auth_token')->plainTextToken;

        return response()->json([
            'token' => $token,
            'user' => $user->load('school'),
            'email_verified' => false,
            'requires_email_verification' => (bool) config('auth.require_email_verification'),
            'message' => 'Cadastro criado. Confirme o e-mail para liberar o acesso.',
        ], 201);
    }

    private function onlyDigits(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }

        return preg_replace('/\D+/', '', $value);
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