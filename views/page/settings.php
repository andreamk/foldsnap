<?php

/**
 * Site-wide settings and maintenance actions.
 *
 * @package FoldSnap
 */

declare(strict_types=1);

use FoldSnap\Controllers\Pages\MainPageController;
use FoldSnap\Core\Integrations\AbilityPermission;
use FoldSnap\Core\Views\View;

defined('ABSPATH') || exit;

$foldsnapView = View::getInstance();
/** @var array{frequency:string,time:string,weekday:int} $foldsnapSchedule */
$foldsnapSchedule = $foldsnapView->getDataValueArrayRequired('resyncSchedule');
/** @var array{mediaCount:string,lastSync:string} $foldsnapStatus */
$foldsnapStatus        = $foldsnapView->getDataValueArrayRequired('libraryStatus');
$foldsnapSaveAction    = $foldsnapView->getAction('save_settings');
$foldsnapAbilitiesMode = $foldsnapView->getDataValueString('abilitiesMode', AbilityPermission::ENABLED);
$foldsnapFrequencies   = [
    'disabled' => __('Disabled', 'foldsnap'),
    'daily'    => __('Daily', 'foldsnap'),
    'weekly'   => __('Weekly', 'foldsnap'),
];
$foldsnapDays          = [
    __('Sunday', 'foldsnap'),
    __('Monday', 'foldsnap'),
    __('Tuesday', 'foldsnap'),
    __('Wednesday', 'foldsnap'),
    __('Thursday', 'foldsnap'),
    __('Friday', 'foldsnap'),
    __('Saturday', 'foldsnap'),
];

?>
<div class="foldsnap-settings">
    <div class="foldsnap-settings__summary">
        <dl>
            <div>
                <dt><?php esc_html_e('Version', 'foldsnap'); ?></dt>
                <dd><?php echo esc_html(FOLDSNAP_VERSION); ?></dd>
            </div>
            <div>
                <dt><?php esc_html_e('Media files', 'foldsnap'); ?></dt>
                <dd id="foldsnap-media-count"><?php echo esc_html($foldsnapStatus['mediaCount']); ?></dd>
            </div>
            <div>
                <dt><?php esc_html_e('Last sync', 'foldsnap'); ?></dt>
                <dd id="foldsnap-last-sync"><?php echo esc_html($foldsnapStatus['lastSync']); ?></dd>
            </div>
        </dl>
        <a href="<?php echo esc_url(admin_url('upload.php')); ?>"><?php esc_html_e('Back to Media Library', 'foldsnap'); ?></a>
    </div>

    <div class="foldsnap-settings__section">
        <h2><?php esc_html_e('Global Settings', 'foldsnap'); ?></h2>
        <form method="post" action="<?php echo esc_url($foldsnapSaveAction->getBaseUrl()); ?>">
            <?php $foldsnapSaveAction->getActionNonceFileds(); ?>
            <table class="form-table" role="presentation">
                <tr>
                    <th scope="row"><label for="foldsnap-resync-frequency"><?php esc_html_e('Automatic folder resync', 'foldsnap'); ?></label></th>
                    <td>
                        <div class="foldsnap-settings__controls">
                            <select id="foldsnap-resync-frequency" name="<?php echo esc_attr(MainPageController::FIELD_RESYNC_FREQUENCY); ?>">
                                <?php foreach ($foldsnapFrequencies as $foldsnapKey => $foldsnapLabel) : ?>
                                    <option value="<?php echo esc_attr($foldsnapKey); ?>" <?php selected($foldsnapSchedule['frequency'], $foldsnapKey); ?>>
                                        <?php echo esc_html($foldsnapLabel); ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                            <span id="foldsnap-resync-weekday-row">
                                <label for="foldsnap-resync-weekday"><?php esc_html_e('Day of the week', 'foldsnap'); ?></label>
                                <select id="foldsnap-resync-weekday" name="<?php echo esc_attr(MainPageController::FIELD_RESYNC_WEEKDAY); ?>">
                                    <?php foreach ($foldsnapDays as $foldsnapDay => $foldsnapLabel) : ?>
                                        <option value="<?php echo esc_attr((string) $foldsnapDay); ?>"
                                            <?php selected($foldsnapSchedule['weekday'], $foldsnapDay); ?>>
                                            <?php echo esc_html($foldsnapLabel); ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                            </span>
                            <span id="foldsnap-resync-time-row">
                                <label for="foldsnap-resync-time"><?php esc_html_e('Time', 'foldsnap'); ?></label>
                                <input type="time" id="foldsnap-resync-time"
                                    name="<?php echo esc_attr(MainPageController::FIELD_RESYNC_TIME); ?>"
                                    value="<?php echo esc_attr($foldsnapSchedule['time']); ?>" required>
                            </span>
                        </div>
                        <p class="description">
                            <?php echo esc_html(sprintf(
                                /* translators: %s: WordPress site timezone. */
                                __('Site timezone: %s. Resync starts on the next site visit after the scheduled time.', 'foldsnap'),
                                $foldsnapView->getDataValueStringRequired('siteTimezone')
                            )); ?>
                        </p>
                    </td>
                </tr>
                <tr>
                    <th scope="row"><label for="foldsnap-zip-file-limit"><?php esc_html_e('Maximum files per ZIP import', 'foldsnap'); ?></label></th>
                    <td>
                        <input type="number" min="1" step="1" required id="foldsnap-zip-file-limit"
                            name="<?php echo esc_attr(MainPageController::FIELD_ZIP_FILE_LIMIT); ?>"
                            value="<?php echo esc_attr($foldsnapView->getDataValueStringRequired('zipFileLimit')); ?>"
                            aria-describedby="foldsnap-zip-file-limit-description">
                        <p class="description" id="foldsnap-zip-file-limit-description">
                            <?php
                            esc_html_e('Increase this limit to import more files at once. Large imports may time out depending on your server.', 'foldsnap');
                            ?>
                        </p>
                    </td>
                </tr>
                <tr>
                    <th scope="row"><label for="foldsnap-abilities-mode"><?php esc_html_e('Abilities', 'foldsnap'); ?></label></th>
                    <td>
                        <select id="foldsnap-abilities-mode" name="<?php echo esc_attr(MainPageController::FIELD_ABILITIES_MODE); ?>"
                            aria-describedby="foldsnap-abilities-description">
                            <option value="disabled" <?php selected($foldsnapAbilitiesMode, AbilityPermission::DISABLED); ?>>
                                <?php esc_html_e('Disabled', 'foldsnap'); ?>
                            </option>
                            <option value="enabled" <?php selected($foldsnapAbilitiesMode, AbilityPermission::ENABLED); ?>>
                                <?php esc_html_e('Enabled', 'foldsnap'); ?>
                            </option>
                            <option value="unsafe" <?php selected($foldsnapAbilitiesMode, AbilityPermission::UNSAFE); ?>>
                                <?php esc_html_e('Enabled — including sensitive actions', 'foldsnap'); ?>
                            </option>
                        </select>
                        <p class="description" id="foldsnap-abilities-description">
                            <?php esc_html_e(
                                'Sensitive actions include deleting folders and media or changing the resync schedule. User permissions still apply.',
                                'foldsnap'
                            ); ?>
                        </p>
                    </td>
                </tr>
            </table>
            <?php submit_button(__('Save settings', 'foldsnap')); ?>
        </form>
    </div>

    <div class="foldsnap-settings__section">
        <h2><?php esc_html_e('Maintenance', 'foldsnap'); ?></h2>
        <p>
            <?php esc_html_e(
                'Recalculate folder counts and storage totals if the numbers look incorrect. Your files and folders will not be changed.',
                'foldsnap'
            ); ?>
        </p>
        <button type="button" class="button" id="foldsnap-recount-btn"><?php esc_html_e('Recount folders', 'foldsnap'); ?></button>
        <span id="foldsnap-recount-status" class="foldsnap-settings__status" role="status"></span>

        <h3><?php esc_html_e('Import from other plugins', 'foldsnap'); ?></h3>
        <p>
            <?php esc_html_e('Choose a plugin to import its folder structure and place media in the corresponding FoldSnap folders.', 'foldsnap'); ?>
            <?php esc_html_e('FoldSnap reuses matching folders and skips media that already have a FoldSnap folder.', 'foldsnap'); ?>
        </p>
        <p class="description">
            <?php esc_html_e('You can resume an interrupted import. Your files and their URLs stay the same.', 'foldsnap'); ?>
            <?php esc_html_e('Wait until the import finishes before reorganizing folders or media in the source plugin.', 'foldsnap'); ?>
        </p>
        <?php
        /** @var array<string,array{label:string,notes:string,available:bool}> $foldsnapSources */
        $foldsnapSources = $foldsnapView->getDataValueArrayRequired('importSources');
        /** @var array{source?:string,run_id?:string} $foldsnapActiveImport */
        $foldsnapActiveImport = $foldsnapView->getDataValueArray('activeImport');
        $foldsnapAvailable    = array_filter($foldsnapSources, static fn(array $source): bool => $source['available']);
        $foldsnapSelected     = $foldsnapActiveImport['source'] ?? array_key_first($foldsnapAvailable) ?? '';
        $foldsnapRunId        = $foldsnapActiveImport['run_id'] ?? '';
        $foldsnapInitialNotes = $foldsnapAvailable[$foldsnapSelected]['notes'] ?? '';
        ?>
        <fieldset id="foldsnap-import-source" <?php disabled('' !== $foldsnapRunId); ?>>
            <legend class="screen-reader-text"><?php esc_html_e('Import source', 'foldsnap'); ?></legend>
            <?php foreach ($foldsnapSources as $foldsnapKey => $foldsnapSource) : ?>
                <?php
                $foldsnapHint = $foldsnapSource['available']
                    /* translators: %s: source plugin name. */
                    ? sprintf(__('Import data from %s is available on this site.', 'foldsnap'), $foldsnapSource['label'])
                    /* translators: %s: source plugin name. */
                    : sprintf(__('No importable data from %s was found on this site.', 'foldsnap'), $foldsnapSource['label']);
                ?>
                <label class="foldsnap-settings__source" data-foldsnap-tooltip="<?php echo esc_attr($foldsnapHint); ?>"
                    <?php echo !$foldsnapSource['available'] || '' !== $foldsnapRunId ? 'tabindex="0"' : ''; ?>>
                    <input type="radio" name="<?php echo esc_attr(MainPageController::FIELD_IMPORT_SOURCE); ?>" value="<?php echo esc_attr($foldsnapKey); ?>"
                        data-import-notes="<?php echo esc_attr($foldsnapSource['notes']); ?>"
                        aria-describedby="foldsnap-hint-<?php echo esc_attr($foldsnapKey); ?>"
                        <?php checked($foldsnapSelected, $foldsnapKey); ?> <?php disabled(!$foldsnapSource['available']); ?>>
                    <?php echo esc_html($foldsnapSource['label']); ?>
                </label>
                <span class="screen-reader-text" id="foldsnap-hint-<?php echo esc_attr($foldsnapKey); ?>"><?php echo esc_html($foldsnapHint); ?></span>
            <?php endforeach; ?>
        </fieldset>
        <div id="foldsnap-import-notes" class="notice notice-warning inline" role="status" <?php echo '' === $foldsnapInitialNotes ? 'hidden' : ''; ?>>
            <p><?php echo esc_html($foldsnapInitialNotes); ?></p>
        </div>
        <p>
            <button type="button" class="button" id="foldsnap-import-btn"
                data-run-id="<?php echo esc_attr($foldsnapRunId); ?>" <?php disabled(!isset($foldsnapAvailable[$foldsnapSelected])); ?>>
                <?php echo '' === $foldsnapRunId ? esc_html__('Import folders', 'foldsnap') : esc_html__('Resume import', 'foldsnap'); ?>
            </button>
        </p>
        <p id="foldsnap-import-status" role="status"></p>
        <noscript><p><?php esc_html_e('JavaScript is required to run the import in batches.', 'foldsnap'); ?></p></noscript>
    </div>
</div>
