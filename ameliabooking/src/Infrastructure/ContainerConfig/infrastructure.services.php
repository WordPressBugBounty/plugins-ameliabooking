<?php

/**
 * Assembling infrastructure services:
 * Instantiating infrastructure services
 */

use AmeliaBooking\Infrastructure\Common\Container;
use AmeliaBooking\Infrastructure\Services\Logger\LogRetentionCleanupService;
use AmeliaBooking\Infrastructure\Services\Logger\MonologChannelLogger;
use AmeliaBooking\Infrastructure\Services\Logger\MonologLoggerFactory;
use AmeliaBooking\Infrastructure\Services\Notification\MailerFactory;
use AmeliaBooking\Infrastructure\Services\Notification\MailgunService;
use AmeliaBooking\Infrastructure\Services\Notification\OutlookService;
use AmeliaBooking\Infrastructure\Services\Notification\PHPMailService;
use AmeliaBooking\Infrastructure\Services\Notification\SMTPService;
use AmeliaBooking\Infrastructure\Services\Notification\WpMailService;

defined('ABSPATH') or die('No script kiddies please!');

/**
 * Logger factory (Monolog stack builder)
 *
 * @param Container $c
 *
 * @return MonologLoggerFactory
 */
$entries['infrastructure.logger.factory'] = function ($c) {
    return new MonologLoggerFactory($c->get('domain.settings.service'));
};

/**
 * Logger Service (Domain LoggerInterface, with channel routing)
 *
 * @param Container $c
 *
 * @return MonologChannelLogger
 */
$entries['infrastructure.logger'] = function ($c) {
    return new MonologChannelLogger($c->get('infrastructure.logger.factory'));
};

/**
 * Log retention cleanup service
 *
 * @param Container $c
 *
 * @return LogRetentionCleanupService
 */
$entries['infrastructure.logger.retention'] = function ($c) {
    return new LogRetentionCleanupService($c->get('domain.settings.service'));
};

/**
 * Data Transfer Service
 *
 * @param Container $c
 *
 * @return \AmeliaBooking\Infrastructure\Services\DataTransfer\DataTransferService
 */
$entries['infrastructure.dataTransfer.service'] = function (Container $c) {
    return new AmeliaBooking\Infrastructure\Services\DataTransfer\DataTransferService($c);
};

/**
 * Mailer Service
 *
 * @param Container $c
 *
 * @return MailgunService|PHPMailService|SMTPService|WpMailService|OutlookService
 */
$entries['infrastructure.mail.service'] = function ($c) {
    return MailerFactory::create($c);
};

/**
 * Report Service
 *
 * @return AmeliaBooking\Infrastructure\Services\Report\Spout\CsvService
 */
$entries['infrastructure.report.csv.service'] = function () {
    return new AmeliaBooking\Infrastructure\Services\Report\Spout\CsvService();
};

/**
 * PayPal Payment Service
 *
 * @param Container $c
 *
 * @return AmeliaBooking\Domain\Services\Payment\PaymentServiceInterface
 */
$entries['infrastructure.payment.payPal.service'] = function ($c) {
    return AmeliaBooking\Infrastructure\Licence\InfrastructureService::getPayPalService($c);
};

/**
 * Stripe Payment Service
 *
 * @param Container $c
 *
 * @return AmeliaBooking\Domain\Services\Payment\PaymentServiceInterface
 */
$entries['infrastructure.payment.stripe.service'] = function ($c) {
    return AmeliaBooking\Infrastructure\Licence\InfrastructureService::getStripeService($c);
};

/**
 * Mollie Payment Service
 *
 * @param Container $c
 *
 * @return AmeliaBooking\Domain\Services\Payment\PaymentServiceInterface
 */
$entries['infrastructure.payment.mollie.service'] = function ($c) {
    return AmeliaBooking\Infrastructure\Licence\InfrastructureService::getMollieService($c);
};

/**
 * Razorpay Payment Service
 *
 * @param Container $c
 *
 * @return AmeliaBooking\Domain\Services\Payment\PaymentServiceInterface
 */
$entries['infrastructure.payment.razorpay.service'] = function ($c) {
    return AmeliaBooking\Infrastructure\Licence\InfrastructureService::getRazorpayService($c);
};

/**
 * Barion Payment Service
 *
 * @param Container $c
 *
 * @return AmeliaBooking\Domain\Services\Payment\PaymentServiceInterface
 */
$entries['infrastructure.payment.barion.service'] = function ($c) {
    return AmeliaBooking\Infrastructure\Licence\InfrastructureService::getBarionService($c);
};

/**
 * Square Payment Service
 *
 * @param Container $c
 *
 * @return AmeliaBooking\Domain\Services\Payment\PaymentServiceInterface
 */
$entries['infrastructure.payment.square.service'] = function ($c) {
    return new AmeliaBooking\Infrastructure\Services\Payment\SquareService(
        $c->get('domain.settings.service'),
        new AmeliaBooking\Infrastructure\Services\Payment\CurrencyService(
            $c->get('domain.settings.service')
        ),
        $c->get('infrastructure.logger'),
        $c->get('infrastructure.middleware.connect.service')
    );
};

/**
 * Middleware Connect Service
 *
 * @param Container $c
 *
 * @return AmeliaBooking\Infrastructure\Services\Middleware\MiddlewareConnectService
 */
$entries['infrastructure.middleware.connect.service'] = function ($c) {
    return new AmeliaBooking\Infrastructure\Services\Middleware\MiddlewareConnectService(
        $c->get('domain.settings.service'),
        $c->get('infrastructure.logger')
    );
};

/**
 * Currency Service
 *
 * @param Container $c
 *
 * @return AmeliaBooking\Infrastructure\Services\Payment\CurrencyService
 */
$entries['infrastructure.payment.currency.service'] = function ($c) {
    return new AmeliaBooking\Infrastructure\Services\Payment\CurrencyService(
        $c->get('domain.settings.service')
    );
};

/**
 * Google Calendar Service
 *
 * @param Container $c
 *
 * @return AmeliaBooking\Infrastructure\Services\Google\AbstractGoogleCalendarService
 */
$entries['infrastructure.google.calendar.service'] = function ($c) {
    return AmeliaBooking\Infrastructure\Licence\InfrastructureService::getCalendarGoogleService($c);
};

/**
 * Google Calendar Middleware Service
 *
 * @param Container $c
 *
 * @return AmeliaBooking\Infrastructure\Services\Google\AbstractGoogleCalendarMiddlewareService
 */
$entries['infrastructure.google.calendar.middleware.service'] = function ($c) {
    return AmeliaBooking\Infrastructure\Licence\InfrastructureService::getCalendarGoogleMiddlewareService($c);
};

/**
 * Mailchimp Service
 *
 * @param Container $c
 *
 * @return AmeliaBooking\Infrastructure\Services\Mailchimp\AbstractMailchimpService
 */
$entries['infrastructure.mailchimp.service'] = function ($c) {
    return AmeliaBooking\Infrastructure\Licence\InfrastructureService::getMailchimpService($c);
};

/**
 * Google Calendar Middleware Service
 *
 * @param Container $c
 *
 * @return AmeliaBooking\Infrastructure\Services\Google\GoogleCalendarMiddlewareService
 */
$entries['infrastructure.google.calendar.middleware.service'] = function ($c) {
    return AmeliaBooking\Infrastructure\Licence\InfrastructureService::getCalendarGoogleMiddlewareService($c);
};

/**
 * Zoom Service
 *
 * @param Container $c
 *
 * @return AmeliaBooking\Infrastructure\Services\Zoom\AbstractZoomService
 */
$entries['infrastructure.zoom.service'] = function ($c) {
    return AmeliaBooking\Infrastructure\Licence\InfrastructureService::getZoomService($c);
};

/**
 * Lesson Space Service
 *
 * @param Container $c
 *
 * @return AmeliaBooking\Infrastructure\Services\LessonSpace\AbstractLessonSpaceService
 */
$entries['infrastructure.lesson.space.service'] = function ($c) {
    return AmeliaBooking\Infrastructure\Licence\InfrastructureService::getLessonSpaceService($c);
};

/**
 * Outlook Calendar Service
 *
 * @param Container $c
 *
 * @return AmeliaBooking\Infrastructure\Services\Outlook\AbstractOutlookCalendarService
 */
$entries['infrastructure.outlook.calendar.service'] = function ($c) {
    return AmeliaBooking\Infrastructure\Licence\InfrastructureService::getCalendarOutlookService($c);
};

/**
 * Google Calendar Middleware Service
 *
 * @param Container $c
 *
 * @return AmeliaBooking\Infrastructure\Services\Outlook\AbstractOutlookCalendarMiddlewareService
 */
$entries['infrastructure.outlook.calendar.middleware.service'] = function ($c) {
    return AmeliaBooking\Infrastructure\Licence\InfrastructureService::getOutlookCalendarMiddlewareService($c);
};

/**
 * Recaptcha Service
 *
 * @param Container $c
 *
 * @return AmeliaBooking\Infrastructure\Services\Recaptcha\AbstractRecaptchaService
 */
$entries['infrastructure.recaptcha.service'] = function ($c) {
    return AmeliaBooking\Infrastructure\Licence\InfrastructureService::getRecaptchaService($c);
};

/**
 * Apple Service
 *
 * @param Container $c
 *
 * @return AmeliaBooking\Infrastructure\Services\Apple\AbstractAppleCalendarService
 */

$entries['infrastructure.apple.calendar.service'] = function ($c) {
    return AmeliaBooking\Infrastructure\Licence\InfrastructureService::getAppleCalendarService($c);
};

/**
 * Social Authentication Service
 *
 * @param Container $c
 *
 * @return AmeliaBooking\Infrastructure\Services\Authentication\AbstractSocialAuthenticationService
 */

$entries['infrastructure.social.authentication.service'] = function ($c) {
    return AmeliaBooking\Infrastructure\Licence\InfrastructureService::getSocialAuthenticationService($c);
};

/**
 * QR Code Service
 *
 * @param Container $c
 *
 * @return AmeliaBooking\Infrastructure\Services\QrCode\AbstractQrCodeInfrastructureService
 */

$entries['infrastructure.qrcode.service'] = function ($c) {
    return AmeliaBooking\Infrastructure\Licence\InfrastructureService::getQrCodeService($c);
};

/**
 * WooCommerce Service
 *
 * @param Container $c
 *
 * @return AmeliaBooking\Infrastructure\WP\Integrations\WooCommerce\AbstractWooCommerceService
 */
$entries['infrastructure.woocommerce.service'] = function ($c) {
    return AmeliaBooking\Infrastructure\Licence\InfrastructureService::getWooCommerceService($c);
};

/**
 * Expo Push API client
 *
 * @param Container $c
 *
 * @return AmeliaBooking\Infrastructure\Services\Mobile\ExpoPushApiClient
 */
$entries['infrastructure.mobile.expoPushApi.client'] = function ($c) {
    return new AmeliaBooking\Infrastructure\Services\Mobile\ExpoPushApiClient(
        $c->getLoggerService()
    );
};

/**
 * Mobile push gateway (Expo implementation)
 *
 * @param Container $c
 *
 * @return AmeliaBooking\Domain\Services\Mobile\MobilePushGatewayInterface
 */
$entries['domain.mobile.pushGateway'] = function ($c) {
    return $c->get('infrastructure.mobile.expoPushApi.client');
};

/**
 * Admin page slug resolver.
 *
 * Holds domain.settings.service so PageSlugService::resolvePrefix() does not construct
 * SettingsService or SettingsStorage itself.
 *
 * @param Container $c
 *
 * @return \AmeliaBooking\Infrastructure\WP\WPMenu\PageSlugService
 */
$entries['infrastructure.wp.pageSlug.service'] = function ($c) {
    return new AmeliaBooking\Infrastructure\WP\WPMenu\PageSlugService(
        $c->get('domain.settings.service')
    );
};
