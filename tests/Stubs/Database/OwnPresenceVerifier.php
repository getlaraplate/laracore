<?php

declare(strict_types=1);

namespace Laraplate\Core\Tests\Stubs\Database;

use Illuminate\Validation\DatabasePresenceVerifier;

/**
 * A presence verifier an application binds itself, which Core's Oracle verifier must leave in place.
 */
final class OwnPresenceVerifier extends DatabasePresenceVerifier {}
