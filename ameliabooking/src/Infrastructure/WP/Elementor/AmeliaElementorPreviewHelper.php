<?php

/**
 * @copyright © Melograno Ventures. All rights reserved.
 * @licence   See LICENCE.md for license details.
 */

namespace Elementor;

/**
 * Static image preview shown in the Elementor editor instead of the shortcode.
 */
class AmeliaElementorPreviewHelper
{
    /**
     * Switches on the widget's own width (container query), not the viewport,
     * so narrow columns get the mobile image.
     */
    public static function render(string $desktopFile, string $mobileFile, string $alt): string
    {
        return sprintf(
            '<div class="amelia-elementor-preview-container">' .
            '<style>' .
            '.amelia-elementor-preview-container{container-type:inline-size;}' .
            '.amelia-elementor-preview-container .amelia-elementor-preview{max-width:100%%;height:auto;display:block;margin:0 auto;}' .
            '.amelia-elementor-preview-container .amelia-elementor-preview--mobile{display:none;}' .
            '@container (max-width: 479px){' .
            '.amelia-elementor-preview-container .amelia-elementor-preview--desktop{display:none;}' .
            '.amelia-elementor-preview-container .amelia-elementor-preview--mobile{display:block;}' .
            '}' .
            '</style>' .
            '<img class="amelia-elementor-preview amelia-elementor-preview--desktop" src="%1$s" alt="%3$s" />' .
            '<img class="amelia-elementor-preview amelia-elementor-preview--mobile" src="%2$s" alt="%3$s" />' .
            '</div>',
            esc_url(AMELIA_URL . 'public/img/shortcode/' . $desktopFile),
            esc_url(AMELIA_URL . 'public/img/shortcode/' . $mobileFile),
            esc_attr($alt)
        );
    }
}
