<?php

/**
 * Site-wide feedback invitation.
 *
 * @package FoldSnap
 */

declare(strict_types=1);

namespace FoldSnap\Controllers\EntryPoints;

use FoldSnap\Core\Controllers\AbstractController;
use FoldSnap\Core\Views\Assets;
use FoldSnap\Services\FeedbackNotice;

final class FeedbackNoticeController extends AbstractController
{
    /**
     * Class constructor.
     */
    protected function __construct()
    {
    }

    /**
     * Register the notice independently of the media interface.
     *
     * @return void
     */
    protected function registerHooks(): void
    {
        add_action('admin_enqueue_scripts', [$this, 'prepare']);
    }

    /**
     * Load the invitation and its assets only for eligible users.
     *
     * @return void
     */
    public function prepare(): void
    {
        $screen = get_current_screen();
        if (null === $screen || !$screen->in_admin('site') || $screen->is_block_editor()) {
            return;
        }

        $editors = [
            'post',
            'site-editor',
            'widgets',
            'customize',
            'nav-menus',
            'plugin-editor',
            'theme-editor',
            'admin_page_seedprod_lite_builder',
        ];
        if (in_array($screen->base, $editors, true) || !FeedbackNotice::shouldShow()) {
            return;
        }

        add_action('all_admin_notices', [$this, 'render']);
        wp_enqueue_style(
            'foldsnap-feedback',
            FOLDSNAP_PLUGIN_URL . '/assets/css/foldsnap-feedback.css',
            ['dashicons'],
            (string) filemtime(FOLDSNAP_PATH . '/assets/css/foldsnap-feedback.css')
        );
        $asset = Assets::getScriptData('foldsnap-feedback');
        wp_enqueue_script(
            'foldsnap-feedback',
            FOLDSNAP_PLUGIN_URL . '/assets/js/foldsnap-feedback.js',
            $asset['dependencies'],
            $asset['version'],
            true
        );
    }

    /**
     * Render the review invitation with WordPress' native dismiss button.
     *
     * @return void
     */
    public function render(): void
    {
        $reviewUrl = 'https://wordpress.org/support/plugin/foldsnap/reviews/#new-post';
        ob_start();
        ?>
        <div class="foldsnap-feedback__body">
            <img class="foldsnap-feedback__logo" src="<?php echo esc_url(FOLDSNAP_LOGO_URL); ?>" alt="" width="56" height="56">
            <div>
                <p class="foldsnap-feedback__title"><strong><?php esc_html_e('Are you enjoying FoldSnap?', 'foldsnap'); ?></strong></p>
                <p><?php esc_html_e('If you like FoldSnap, help us grow!', 'foldsnap'); ?></p>
                <ul class="foldsnap-feedback__list">
                    <li>
                        <?php
                        $stars = '<span class="foldsnap-feedback__stars" aria-hidden="true">' .
                            str_repeat('<span class="dashicons dashicons-star-filled"></span>', 5) . '</span>';
                        printf(
                            /* translators: 1: Five decorative stars. 2 and 3: Opening and closing review link. */
                            esc_html__('Leave us a %1$s %2$sfive‑star review on WordPress.org%3$s.', 'foldsnap'),
                            wp_kses_post($stars),
                            '<a class="foldsnap-feedback__review" href="' . esc_url($reviewUrl) . '" target="_blank" rel="noopener noreferrer"><strong>',
                            '</strong></a>'
                        );
                        ?>
                    </li>
                    <li>
                        <?php
                        printf(
                            /* translators: 1: Opening bold tag. 2: Closing bold tag. */
                            esc_html__('Share FoldSnap on %1$sReddit%2$s or in your favorite %1$sWordPress community%2$s.', 'foldsnap'),
                            '<strong>',
                            '</strong>'
                        );
                        ?>
                    </li>
                </ul>
                <p class="foldsnap-feedback__help"><strong><?php esc_html_e('Need help?', 'foldsnap'); ?></strong></p>
                <p>
                    <?php
                    printf(
                        /* translators: 1: Support forum link. 2: GitHub issues link. */
                        esc_html__('Visit our %1$s or %2$s.', 'foldsnap'),
                        '<a href="https://wordpress.org/support/plugin/foldsnap/" target="_blank" rel="noopener noreferrer">' .
                            esc_html__('support forum', 'foldsnap') . '</a>',
                        '<a href="https://github.com/andreamk/foldsnap/issues" target="_blank" rel="noopener noreferrer">' .
                            esc_html__('report issues and suggest improvements on GitHub', 'foldsnap') . '</a>'
                    );
                    ?>
                </p>
                <div class="foldsnap-feedback__actions">
                    <a class="button button-primary" href="<?php echo esc_url($reviewUrl); ?>"
                        target="_blank" rel="noopener noreferrer"><?php esc_html_e('Review FoldSnap', 'foldsnap'); ?></a>
                    <button type="button" class="button button-secondary foldsnap-feedback__close">
                        <?php esc_html_e('Close this message', 'foldsnap'); ?>
                    </button>
                </div>
                <p class="foldsnap-feedback__note">
                    <?php esc_html_e('This is a one-time invitation. Once dismissed, it will never appear again.', 'foldsnap'); ?>
                </p>
            </div>
        </div>
        <?php
        wp_admin_notice(
            (string) ob_get_clean(),
            [
                'type'               => 'info',
                'dismissible'        => true,
                'additional_classes' => ['foldsnap-feedback'],
                'paragraph_wrap'     => false,
            ]
        );
    }
}
