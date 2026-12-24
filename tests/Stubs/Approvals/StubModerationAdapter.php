<?php

declare(strict_types=1);

namespace Laraplate\Core\Tests\Stubs\Approvals;

use Laraplate\Core\Contracts\ModerationAdapter;
use Laraplate\Core\Data\ModerationInput;
use Laraplate\Core\Data\ModerationRequest;
use Laraplate\Core\Models\Modification;
use Laraplate\Core\Tests\Stubs\HasApprovalsStubModel;

/**
 * Offers automated moderation for {@see HasApprovalsStubModel}, the way a module registers an
 * adapter for its own content, so Core tests need no module to have a moderated model.
 */
final readonly class StubModerationAdapter implements ModerationAdapter
{
    public function modelClass(): string
    {
        return HasApprovalsStubModel::class;
    }

    public function supports(Modification $modification): bool
    {
        return $modification->modifiable_type === HasApprovalsStubModel::class;
    }

    public function build(Modification $modification): ModerationRequest
    {
        return new ModerationRequest(
            input: new ModerationInput(subjectText: '', locale: 'en', contextSections: [], profile: 'core.stub'),
            systemPrompt: 'Moderate.',
            userPrompt: '',
        );
    }
}
