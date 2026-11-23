
<?php

use Illuminate\Support\Facades\Route;

Route::get('/', function () {
    return response()->json([
        'application' => 'PressingPro',
        'message' => 'API opérationnelle.',
        'status' => 'success',
    ]);
});
