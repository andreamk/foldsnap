<?php

/**
 * A functional group shared by the Abilities and CLI adapters.
 *
 * @package FoldSnap
 */

declare(strict_types=1);

namespace FoldSnap\Core\Integrations;

use WP_Error;

/**
 * @phpstan-type ApiCommand array{
 *   method:string,
 *   description:string,
 *   input:array<string,mixed>,
 *   output:array<string,mixed>,
 *   positional?:list<string>,
 *   readonly?:bool,
 *   destructive?:bool,
 *   sensitive?:bool,
 *   idempotent?:bool,
 *   capability?:string,
 *   permission_description?:string,
 *   cli_name?:string,
 *   cli_input?:array<string,mixed>,
 *   cli_positional?:list<string>
 * }
 */
abstract class AbstractApiGroup
{
    /**
     * Return the public name used to discover this API group.
     *
     * @return string Public group name.
     */
    abstract public function getName(): string;

    /**
     * Describe the commands exposed by this group.
     *
     * @return array<string,ApiCommand> Exposed methods and their contracts.
     */
    abstract public function getCommands(): array;

    /**
     * Check the authenticated ability caller; CLI does not use this gate.
     *
     * @param string              $command Command name.
     * @param array<string,mixed> $input   Validated input.
     *
     * @return bool|WP_Error
     */
    public function checkPermission(string $command, array $input): bool|WP_Error
    {
        return current_user_can($this->getCommands()[$command]['capability'] ?? 'upload_files');
    }
}
