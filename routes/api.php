<?php

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\StudentController;
use App\Http\Controllers\Api\ClassSessionController;
use App\Http\Controllers\Api\PlanController;
use App\Http\Controllers\Api\CertificateTemplateController;
use App\Http\Controllers\Api\CertificateController;
use App\Http\Controllers\Api\GuardianController;
use App\Http\Controllers\Api\ClassroomController;
use App\Http\Controllers\Api\InstructorController;
use App\Http\Controllers\Api\SubjectController;
use App\Http\Controllers\Api\EnrollmentController;
use App\Http\Controllers\Api\AttendanceController;
use App\Http\Controllers\Api\GradeController;
use App\Http\Controllers\Api\SchoolInviteController;
use App\Http\Controllers\Api\SchoolTypeController;
use App\Http\Controllers\Api\ModalityController;
use App\Http\Controllers\Api\SubscriptionController;
use App\Http\Controllers\Api\StripeWebhookController;
use App\Http\Controllers\Api\DashboardController;
use App\Http\Controllers\Api\FinanceController;
use App\Http\Controllers\Api\SchoolPaymentPlanController;
use App\Http\Controllers\Api\PaymentMethodController;
use App\Http\Controllers\Api\StudentPaymentPlanController;
use App\Http\Controllers\Api\PaymentController;
use App\Http\Controllers\Api\ProductController;
use App\Http\Controllers\Api\ExpenseController;
use App\Http\Controllers\Api\IncomeController;
use App\Http\Controllers\Api\WhatsAppSessionController;
use App\Http\Controllers\Api\WhatsAppWebhookController;
use App\Http\Controllers\Api\BannerController;

Route::prefix('v1')->group(function () {

    // Health check
    Route::get('status', function () {
        return response()->json(['status' => 'API V1 Class Up is alive!'], 200);
    });

    // Public authentication routes (limite estreito contra forca bruta)
    Route::middleware('throttle:auth')->group(function () {
        Route::post('login', [AuthController::class, 'login']);
        Route::post('register', [AuthController::class, 'register']);
        Route::post('forgot-password', [AuthController::class, 'forgotPassword']);
    });
    Route::get('reset-password/{token}', function (Request $request, $token) {
        $email = $request->query('email');
        return redirect(config('app.frontend_url') . "/?token={$token}&email={$email}");
    })->name('password.reset');
    Route::post('reset-password', [AuthController::class, 'resetPassword'])
        ->middleware('throttle:auth')
        ->name('password.update');

    // Confirmacao de e-mail pelo link assinado enviado no cadastro
    Route::get('email/verify/{id}/{hash}', [AuthController::class, 'verifyEmail'])
        ->middleware(['auth:sanctum', 'signed', 'throttle:auth'])
        ->name('verification.verify');

    // Public plans route
    Route::get('plans', [PlanController::class, 'index']);

    // Public school configuration routes
    Route::get('school-types', [SchoolTypeController::class, 'index']);
    Route::get('modalities', [ModalityController::class, 'index']);

    // Stripe webhook (must not require authentication)
    Route::post('webhooks/stripe', [StripeWebhookController::class, 'handle'])->withoutMiddleware('auth:sanctum');

    // Webhook da WAHA (autenticidade via HMAC configurado em WAHA_WEBHOOK_HMAC_KEY)
    Route::post('webhooks/waha', [WhatsAppWebhookController::class, 'handle'])->name('webhooks.waha');

    // Subscription cancel (public route, no auth required)
    Route::get('subscription/checkout-canceled', [SubscriptionController::class, 'checkoutCanceled'])->name('subscription.cancel');

    Route::middleware('auth:sanctum')->group(function () {
        // Authentication endpoints
        Route::post('/logout', [AuthController::class, 'logout']);
        Route::get('/me', [AuthController::class, 'me']);
        Route::post('email/verification-notification', [AuthController::class, 'resendVerificationEmail'])
            ->middleware('throttle:auth')
            ->name('verification.send');

        // Convites da escola (somente admin)
        Route::get('invites', [SchoolInviteController::class, 'index'])->name('invites.index');
        Route::post('invites', [SchoolInviteController::class, 'store'])->name('invites.store');
        Route::delete('invites/{invite}', [SchoolInviteController::class, 'destroy'])->name('invites.destroy');

        // Subscription management (requires authentication but NOT subscription validation)
        Route::get('subscription/status', [SubscriptionController::class, 'status']);
        Route::get('subscription/invoices', [SubscriptionController::class, 'invoices']);
        Route::post('subscription/checkout', [SubscriptionController::class, 'checkout'])->name('subscription.checkout');
        Route::post('subscription/confirm', [SubscriptionController::class, 'confirm']);
        Route::post('subscription/cancel', [SubscriptionController::class, 'cancel']);
        Route::post('subscription/resume', [SubscriptionController::class, 'resume']);

        // School configuration (not subscription dependent)
        // Catalogo global: somente leitura (ver SchoolTypeController)
        Route::get('school-types/{school_type}', [SchoolTypeController::class, 'show']);
        Route::apiResource('modalities', ModalityController::class)->except('index');

        // Dashboard & Finance (require subscription)
        Route::get('dashboard/student-growth', [DashboardController::class, 'studentGrowth'])
            ->middleware('validate.subscription:relatorios_basicos');
        Route::get('finance/summary', [FinanceController::class, 'summary'])
            ->middleware('validate.subscription:relatorios_avancados');

        // Student endpoints (no subscription required)
        Route::get('students/{student}/enrollments', [StudentController::class, 'enrollments'])->name('students.enrollments');
        Route::get('students/{student}/payments', [StudentController::class, 'payments'])->name('students.payments');
        Route::get('students/{student}/attendances', [StudentController::class, 'attendances'])->name('students.attendances');
        Route::get('students/{student}/grades', [StudentController::class, 'grades'])->name('students.grades');
        Route::apiResource('students', StudentController::class)->middleware('verified');

        // Classes endpoint (no subscription required - users need to see their dependents' classes)
        Route::apiResource('classes', ClassSessionController::class)->middleware('verified');

        // Guardian subscriptions endpoint (no subscription required - users need to see their payment plans)
        Route::get('guardians/subscriptions', [GuardianController::class, 'subscriptions'])->name('guardians.subscriptions');

        // O responsavel completa o proprio telefone sem depender da
        // assinatura da escola: a assinatura e do usuario admin, e um
        // responsavel nunca tem a sua.
        Route::put('guardians/me/phone', [GuardianController::class, 'updateMyPhone'])->name('guardians.updateMyPhone');

        // All protected routes that require active subscription
        Route::middleware(['verified', 'validate.subscription'])->group(function () {
            Route::apiResource('certificate-templates', CertificateTemplateController::class)
                ->middleware('validate.subscription:gerar_certificados');
            Route::apiResource('certificates', CertificateController::class)
                ->middleware('validate.subscription:gerar_certificados');

            // Antes do apiResource, senao {guardian} captura estes caminhos.
            Route::get('guardians/missing-phone', [GuardianController::class, 'missingPhone'])->name('guardians.missingPhone');
            Route::put('guardians/{guardian}/phone', [GuardianController::class, 'updatePhone'])->name('guardians.updatePhone');
            Route::apiResource('guardians', GuardianController::class);
            Route::apiResource('instructors', InstructorController::class);
            Route::apiResource('classrooms', ClassroomController::class)
                ->middleware('validate.subscription:gerenciar_turmas');
            Route::apiResource('subjects', SubjectController::class);
            Route::apiResource('enrollments', EnrollmentController::class)
                ->middleware('validate.subscription:gerenciar_turmas');
            Route::apiResource('attendances', AttendanceController::class)
                ->middleware('validate.subscription:rastrear_frequencia');
            Route::apiResource('grades', GradeController::class)
                ->middleware('validate.subscription:gerenciar_notas');

            // Payment system routes
            Route::apiResource('school-payment-plans', SchoolPaymentPlanController::class);
            Route::apiResource('payment-methods', PaymentMethodController::class);
            Route::apiResource('student-payment-plans', StudentPaymentPlanController::class);
            Route::apiResource('payments', PaymentController::class);
            Route::post('payments/{payment}/mark-as-paid', [PaymentController::class, 'markAsPaid'])->name('payments.markAsPaid');
            Route::post('payments/{payment}/send-reminder', [PaymentController::class, 'sendReminder'])->name('payments.sendReminder');
            Route::get('payments/{payment}/reminders', [PaymentController::class, 'reminders'])->name('payments.reminders');

            // Financial management routes
            Route::apiResource('products', ProductController::class);
            Route::apiResource('expenses', ExpenseController::class);
            Route::apiResource('incomes', IncomeController::class);

            // Banner routes
            Route::apiResource('banners', BannerController::class);

            // WhatsApp (WAHA) - sessoes da escola
            Route::prefix('whatsapp/sessions')->name('whatsapp.sessions.')->group(function () {
                Route::get('/', [WhatsAppSessionController::class, 'index'])->name('index');
                Route::post('/', [WhatsAppSessionController::class, 'store'])->name('store');
                Route::get('{whatsappSession}', [WhatsAppSessionController::class, 'show'])->name('show');
                Route::delete('{whatsappSession}', [WhatsAppSessionController::class, 'destroy'])->name('destroy');

                Route::get('{whatsappSession}/qr', [WhatsAppSessionController::class, 'qrCode'])->name('qr');
                Route::post('{whatsappSession}/pairing-code', [WhatsAppSessionController::class, 'pairingCode'])->name('pairingCode');
                Route::get('{whatsappSession}/me', [WhatsAppSessionController::class, 'me'])->name('me');
                Route::get('{whatsappSession}/check-number', [WhatsAppSessionController::class, 'checkNumber'])->name('checkNumber');

                Route::post('{whatsappSession}/start', [WhatsAppSessionController::class, 'start'])->name('start');
                Route::post('{whatsappSession}/stop', [WhatsAppSessionController::class, 'stop'])->name('stop');
                Route::post('{whatsappSession}/restart', [WhatsAppSessionController::class, 'restart'])->name('restart');
                Route::post('{whatsappSession}/logout', [WhatsAppSessionController::class, 'logout'])->name('logout');

                Route::post('{whatsappSession}/send-text', [WhatsAppSessionController::class, 'sendText'])->name('sendText');
                Route::post('{whatsappSession}/send-image', [WhatsAppSessionController::class, 'sendImage'])->name('sendImage');
                Route::post('{whatsappSession}/send-file', [WhatsAppSessionController::class, 'sendFile'])->name('sendFile');
            });
        });
    });
});
