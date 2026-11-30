<?php

use App\Broadcasting\SchoolChannel;
use App\Models\User;
use Illuminate\Support\Facades\Broadcast;

/*
|--------------------------------------------------------------------------
| Canais de broadcast
|--------------------------------------------------------------------------
|
| Canal privado por escola: eventos de presenca ao vivo chegam apenas aos
| usuarios daquele tenant.
|
*/

Broadcast::channel('school.{schoolId}', function (User $user, $schoolId) {
    return app(SchoolChannel::class)->join($user, $schoolId);
});
