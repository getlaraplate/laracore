<?php

declare(strict_types=1);

namespace Laraplate\Core\Install;

use Override;
use PhpParser\Node\Expr\Array_;
use PhpParser\PrettyPrinter\Standard;

/**
 * The printer of the patched `User` model: the standard printer, except that an array literal the patch builds with
 * the `multiline` attribute is printed one item per line, as the arrays of a Laravel model are written.
 */
final class UserModelPrinter extends Standard
{
    /**
     * The node attribute that asks for one item per line.
     */
    public const string MULTILINE = 'multiline';

    #[Override]
    protected function pExpr_Array(Array_ $node): string
    {
        if ($node->getAttribute(self::MULTILINE) !== true || $node->items === []) {
            return parent::pExpr_Array($node);
        }

        return '[' . $this->pCommaSeparatedMultiline($node->items, true) . $this->nl . ']';
    }
}
