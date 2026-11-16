<?php

/**
 * @copyright © TMS-Plugins. All rights reserved.
 * @licence   See LICENCE.md for license details.
 */

?>
<?php $ameliaMountId = \AmeliaBooking\Infrastructure\WP\ShortcodeService\AmeliaBookingShortcodeService::generateMountId(); ?>

<script>
  window.wpAmeliaNonce = '<?php echo esc_js(wp_create_nonce('ajax-nonce')); ?>';
  window.ameliaReviewFormData = {
    token: '<?php echo esc_js($atts['token']); ?>',
    counter: '<?php echo esc_js($atts['counter']); ?>',
    mountId: '<?php echo esc_js($ameliaMountId); ?>',
  };
</script>

<div
  id="amelia-v2-booking-<?php echo esc_attr($atts['counter']); ?>"
  class="amelia-v2-booking amelia-review-form"
  data-amelia-mount="<?php echo esc_attr($ameliaMountId); ?>"
>
</div>
