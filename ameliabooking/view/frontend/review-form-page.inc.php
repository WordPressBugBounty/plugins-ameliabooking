<?php

/**
 * @copyright © Melograno Ventures. All rights reserved.
 * @licence   See LICENCE.md for license details.
 */

?>
<!DOCTYPE html>
<html <?php language_attributes(); ?>>
<head>
    <meta charset="<?php bloginfo('charset'); ?>">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <?php wp_head(); ?>
    <style>
        body.amelia-review-form-page {
            margin: 0;
            background: #f8fafc;
            min-height: 100vh;
        }

        .amelia-review-form-page-wrap {
            min-height: 100vh;
            display: flex;
            align-items: flex-start;
            justify-content: center;
            padding: 32px 16px 48px;
            box-sizing: border-box;
        }
    </style>
</head>
<body <?php body_class('amelia-review-form-page'); ?>>
    <div class="amelia-review-form-page-wrap">
        <?php include AMELIA_PATH . '/view/frontend/review-form.inc.php'; ?>
    </div>
    <?php wp_footer(); ?>
</body>
</html>
