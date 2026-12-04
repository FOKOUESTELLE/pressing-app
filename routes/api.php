<?php

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\CategoryController;
use App\Http\Controllers\Api\OrderController;
use App\Http\Controllers\Api\OrderItemController;
use App\Http\Controllers\Api\PaymentController;
use App\Http\Controllers\Api\ReceiptController;
use App\Http\Controllers\Api\MissionController;
use App\Http\Controllers\Api\UserController;
use App\Http\Controllers\Api\NotificationController;
use App\Http\Controllers\Api\EmailVerificationController;
use App\Http\Controllers\Api\EstablishmentController;
use App\Http\Controllers\Api\StaffAssignmentController;
use App\Http\Controllers\Api\EstablishmentTariffController;
use App\Http\Controllers\Api\CashSessionController;
use App\Http\Controllers\Api\CashTransactionController;
use App\Http\Controllers\Api\StockController;
use App\Http\Controllers\Api\ComplaintController;


    Route::post('/register', [AuthController::class, 'register']);
    Route::post('/login', [AuthController::class, 'login']);
    // Vérification de l'adresse e-mail
    Route::get('/email/verify/{id}/{hash}', [EmailVerificationController::class, 'verify'])
        ->middleware('signed')
        ->name('verification.verify');

    Route::post('/email/verification-notification', [EmailVerificationController::class,'resend'])
    ->middleware('auth:sanctum');

    Route::post('/forgot-password', [AuthController::class, 'forgotPassword']);
    Route::post('/reset-password', [AuthController::class, 'resetPassword']);
    Route::post('/logout', [AuthController::class, 'logout'])
        ->middleware('auth:sanctum');

        // Gestion de la corbeille des utilisateurs
    Route::get('/users-trash', [UserController::class, 'trash'])
        ->middleware(['auth:sanctum', 'role:ADMIN']);

    Route::patch('/users/{id}/restore', [UserController::class, 'restore'])
        ->middleware(['auth:sanctum', 'role:ADMIN']);

    Route::delete('/users/{id}/force-delete', [UserController::class, 'forceDelete'])
        ->middleware(['auth:sanctum', 'role:ADMIN']);

    Route::get('/user', function (Request $request) {
        return $request->user();
    })->middleware('auth:sanctum');

    Route::put('/user/profile', [UserController::class, 'updateProfile'])
        ->middleware('auth:sanctum');

    Route::put('/user/change-password', [UserController::class, 'changePassword'])
        ->middleware('auth:sanctum');

    Route::get('/coursiers', [UserController::class, 'coursiers'])
        ->middleware(['auth:sanctum', 'role:RESPONSABLE_ETABLISSEMENT,ADMIN']);

    Route::apiResource('categories', CategoryController::class)
        ->middleware(['auth:sanctum', 'role:RESPONSABLE_ETABLISSEMENT,ADMIN']);
        
        // Gestion de la corbeille des catégories
    Route::get('/categories-trash', [CategoryController::class, 'trash'])
        ->middleware(['auth:sanctum', 'role:RESPONSABLE_ETABLISSEMENT,ADMIN']);

    Route::patch('/categories/{id}/restore', [CategoryController::class, 'restore'])
        ->middleware(['auth:sanctum', 'role:RESPONSABLE_ETABLISSEMENT,ADMIN']);

    Route::delete('/categories/{id}/force-delete', [CategoryController::class, 'forceDelete'])
        ->middleware(['auth:sanctum', 'role:RESPONSABLE_ETABLISSEMENT,ADMIN']);

    Route::apiResource('orders', OrderController::class)
        ->middleware(['auth:sanctum', 'role:CLIENT,RESPONSABLE_ETABLISSEMENT,AGENT_ACCUEIL,AGENT_PRODUCTION,CAISSIER,ADMIN', 'client.verified']);
        
    Route::patch('/orders/{order}/take-charge', [OrderController::class, 'takeCharge'])
        ->middleware(['auth:sanctum', 'role:RESPONSABLE_ETABLISSEMENT']);

    Route::post('/orders/{order}/send-recap', [OrderController::class, 'sendRecap'])
        ->middleware(['auth:sanctum', 'role:RESPONSABLE_ETABLISSEMENT']);

    Route::post('/orders/{order}/confirm-recap', [OrderController::class, 'confirmRecap'])
        ->middleware(['auth:sanctum', 'role:CLIENT', 'client.verified']);

    Route::post('/orders/{order}/request-recap-correction', [OrderController::class, 'requestRecapCorrection'])
        ->middleware(['auth:sanctum', 'role:CLIENT', 'client.verified']);

    Route::post('/orders/{order}/resend-recap', [OrderController::class, 'resendRecap'])
        ->middleware(['auth:sanctum', 'role:RESPONSABLE_ETABLISSEMENT']);
        
    Route::apiResource('order-items', OrderItemController::class)
        ->middleware(['auth:sanctum', 'role:CLIENT,AGENT_ACCUEIL,RESPONSABLE_ETABLISSEMENT,CAISSIER,ADMIN', 'client.verified']);

    Route::apiResource('payments', PaymentController::class)
        ->only(['index', 'show', 'store'])
        ->middleware(['auth:sanctum', 'role:CLIENT,RESPONSABLE_ETABLISSEMENT,CAISSIER,ADMIN', 'client.verified']);

    Route::apiResource('receipts', ReceiptController::class)
        ->only(['index', 'show'])
        ->middleware(['auth:sanctum', 'role:CLIENT,RESPONSABLE_ETABLISSEMENT,CAISSIER,ADMIN', 'client.verified']);  

    // Gestion des missions
    Route::middleware([
        'auth:sanctum',
        'role:CLIENT,COURSIER,RESPONSABLE_ETABLISSEMENT,ADMIN',
    ])->group(function () {

        Route::apiResource('missions', MissionController::class);

    });
    Route::get('/users', [UserController::class, 'index'])
        ->middleware(['auth:sanctum', 'role:RESPONSABLE_ETABLISSEMENT,ADMIN']);

    Route::get('/users/{user}', [UserController::class, 'show'])
        ->middleware(['auth:sanctum', 'role:RESPONSABLE_ETABLISSEMENT,ADMIN']);

    Route::apiResource('users', UserController::class)
        ->except(['index', 'show'])
        ->middleware(['auth:sanctum', 'role:ADMIN']);

        // Gestion des notifications
    Route::middleware('auth:sanctum')->group(function () {
        Route::get('/notifications', [NotificationController::class, 'index']);
        Route::patch('/notifications/read-all', [NotificationController::class, 'markAllAsRead']);
        Route::patch('/notifications/{id}/read', [NotificationController::class, 'markAsRead']);
        Route::delete('/notifications/{id}', [NotificationController::class, 'destroy']);
    });

    Route::post('/missions/{mission}/confirm-completion', [MissionController::class, 'confirmCompletion'])
        ->middleware(['auth:sanctum', 'role:CLIENT', 'client.verified']);

    // Gestion des établissements
    Route::apiResource('establishments', EstablishmentController::class)
        ->except(['destroy'])
        ->middleware(['auth:sanctum', 'role:ADMIN']);

    Route::patch('/establishments/{id}/activate', [EstablishmentController::class, 'activate'])
        ->middleware(['auth:sanctum', 'role:ADMIN']);

    Route::patch('/establishments/{id}/deactivate', [EstablishmentController::class, 'deactivate'])
        ->middleware(['auth:sanctum', 'role:ADMIN']);

        // Gestion des affectations de personnel
    Route::middleware(['auth:sanctum', 'role:ADMIN'])->group(function () {

    Route::apiResource('staff-assignments', StaffAssignmentController::class);

    Route::patch(
            '/staff-assignments/{id}/activate',
            [StaffAssignmentController::class, 'activate']
        );

    Route::patch(
            '/staff-assignments/{id}/deactivate',
            [StaffAssignmentController::class, 'deactivate']
        );

    });

        //Gestion des tarifs des établissements
    Route::middleware([
        'auth:sanctum',
        'role:ADMIN,RESPONSABLE_ETABLISSEMENT'
    ])->group(function () {

    Route::apiResource(
        'establishment-tariffs',
        EstablishmentTariffController::class
    );

    Route::patch(
        '/establishment-tariffs/{id}/activate',
        [EstablishmentTariffController::class, 'activate']
    );

    Route::patch(
        '/establishment-tariffs/{id}/deactivate',
        [EstablishmentTariffController::class, 'deactivate']
    );

    });

    //Gestion des sessions de caisse

    Route::middleware([
        'auth:sanctum',
        'role:CAISSIER,RESPONSABLE_ETABLISSEMENT,ADMIN'
    ])->group(function () {

        Route::apiResource('cash-sessions', CashSessionController::class)
            ->only(['index', 'store', 'show']);

        // Action particulière : clôturer une session
        Route::patch(
            'cash-sessions/{cashSession}/close',
            [CashSessionController::class, 'close']
        );

        // Gestion des mouvements de caisse
        Route::middleware([
            'auth:sanctum',
            'role:CAISSIER,RESPONSABLE_ETABLISSEMENT,ADMIN'
        ])->group(function () {

            Route::apiResource('cash-transactions', CashTransactionController::class)
                ->only(['index', 'store', 'show']);
        });
    });


    Route::middleware(['auth:sanctum'])->group(function () {

    // Consultation du stock et des mouvements
    Route::middleware([
        'role:ADMIN,RESPONSABLE_ETABLISSEMENT,AGENT_PRODUCTION',
    ])->group(function () {

        Route::apiResource('stock-items', StockController::class)
            ->only(['index', 'show'])
            ->parameters(['stock-items' => 'stockItem']);

        Route::get(
            'stock-items/{stockItem}/movements',
            [StockController::class, 'movements']
        );

        Route::post(
            'stock-items/{stockItem}/movements',
            [StockController::class, 'storeMovement']
        );
    });

    // Gestion des articles : responsable et administrateur
    Route::apiResource('stock-items', StockController::class)
        ->only(['store', 'update', 'destroy'])
        ->middleware('role:ADMIN,RESPONSABLE_ETABLISSEMENT')
        ->parameters(['stock-items' => 'stockItem']);
    });

    
    Route::middleware(['auth:sanctum'])->group(function () {

        // Consultation des réclamations
        Route::apiResource('complaints', ComplaintController::class)
            ->only(['index', 'show'])
            ->middleware('role:CLIENT,RESPONSABLE_ETABLISSEMENT,ADMIN');

        // Création d'une réclamation par un client
        Route::post('complaints', [ComplaintController::class, 'store'])
            ->middleware('role:CLIENT');

        // Traitement par le responsable de l'établissement
        Route::apiResource('complaints', ComplaintController::class)
            ->only(['update'])
            ->middleware('role:RESPONSABLE_ETABLISSEMENT');
    });
