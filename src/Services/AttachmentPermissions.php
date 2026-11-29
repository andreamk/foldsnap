<?php

/**
 * WordPress object permissions for attachment operations.
 *
 * @package FoldSnap
 */

declare(strict_types=1);

namespace FoldSnap\Services;

/**
 * A batch passes only when the current user has the capability for every attachment.
 */
final class AttachmentPermissions
{
    /**
     * Check whether the current user can read every requested attachment.
     *
     * @param int|int[] $ids Attachment ID or IDs.
     *
     * @return bool
     */
    public static function canRead(int|array $ids): bool
    {
        return self::allows('read_post', $ids);
    }

    /**
     * Check whether the current user can edit every requested attachment.
     *
     * @param int|int[] $ids Attachment ID or IDs.
     *
     * @return bool
     */
    public static function canEdit(int|array $ids): bool
    {
        return self::allows('edit_post', $ids);
    }

    /**
     * Check whether the current user can delete every requested attachment.
     *
     * @param int|int[] $ids Attachment ID or IDs.
     *
     * @return bool
     */
    public static function canDelete(int|array $ids): bool
    {
        return self::allows('delete_post', $ids);
    }

    /**
     * Check the capability against each attachment and stop at the first denial.
     *
     * @param string    $capability WordPress object capability.
     * @param int|int[] $ids        Attachment ID or IDs.
     *
     * @return bool
     */
    private static function allows(string $capability, int|array $ids): bool
    {
        foreach ((array) $ids as $id) {
            if (!current_user_can($capability, $id)) {
                return false;
            }
        }
        return true;
    }
}
