<?php

declare(strict_types=1);

use Illuminate\Foundation\Auth\User;
use Illuminate\Support\Facades\Event;
use Laraplate\Core\Actions\Users\LeaveImpersonationAction;
use Laraplate\Core\Events\UserLeftImpersonation;
use Laraplate\Core\Http\Resources\UserInfoResponse;

it('leaves impersonation and dispatches event', function (): void {
    Event::fake();

    $current = new class extends User
    {
        public bool $left = false;

        public function leaveImpersonation(): void
        {
            $this->left = true;
        }
    };

    $action = new LeaveImpersonationAction();
    $response = $action($current);

    expect($current->left)->toBeTrue();
    expect($response)->toBeInstanceOf(UserInfoResponse::class);
    Event::assertDispatched(UserLeftImpersonation::class);
});
