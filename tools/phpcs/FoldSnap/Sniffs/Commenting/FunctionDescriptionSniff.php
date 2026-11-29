<?php

declare(strict_types=1);

namespace FoldSnap\Sniffs\Commenting;

use PHP_CodeSniffer\Files\File;
use PHP_CodeSniffer\Sniffs\Sniff;
use SlevomatCodingStandard\Helpers\DocCommentHelper;

/**
 * Require a short description in the PHPDoc of named functions and methods.
 */
final class FunctionDescriptionSniff implements Sniff
{
    /**
     * Listen for named functions, including methods.
     *
     * @return int[]
     */
    public function register(): array
    {
        return [T_FUNCTION];
    }

    /**
     * Report a function PHPDoc that has annotations but no description.
     *
     * @param File $phpcsFile File being checked.
     * @param int  $stackPtr  Position of the function declaration.
     *
     * @return void
     */
    public function process(File $phpcsFile, mixed $stackPtr): void
    {
        $comment = DocCommentHelper::findDocCommentOpenPointer($phpcsFile, $stackPtr);
        if ($comment !== null && DocCommentHelper::getDocCommentDescription($phpcsFile, $comment) === null) {
            $phpcsFile->addError('Missing short description for %s().', $comment, 'MissingShort', [$phpcsFile->getDeclarationName($stackPtr)]);
        }
    }
}
