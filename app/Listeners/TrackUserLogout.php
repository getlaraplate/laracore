<?php

declare(strict_types=1);

namespace Laraplate\Core\Listeners;

use Illuminate\Auth\Events\Logout;
use Laraplate\Core\Models\User;

final class TrackUserLogout
{
    public function handle(Logout $event): void
    {
        /** @var User $user */
        $user = $event->user;
        // $sessionId = session()->getId();
        // Remove session from the database
        $user->license?->delete();
    }
}
