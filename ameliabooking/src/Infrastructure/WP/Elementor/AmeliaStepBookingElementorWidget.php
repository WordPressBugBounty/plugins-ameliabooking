<?php

/**
 * @copyright © Melograno Ventures. All rights reserved.
 * @licence   See LICENCE.md for license details.
 */

namespace Elementor;

use AmeliaBooking\Infrastructure\WP\GutenbergBlock\GutenbergBlock;
use AmeliaBooking\Infrastructure\WP\Translations\BackendStrings;

/**
 * Class AmeliaStepBookingElementorWidget
 *
 * @package AmeliaBooking\Infrastructure\WP\Elementor
 */
class AmeliaStepBookingElementorWidget extends ElementorSharedShortcodeWidget
{
    protected $controls_data;

    public function get_name()
    {
        return 'stepbooking';
    }

    public function get_title()
    {
        return AmeliaElementorWhiteLabelHelper::label(BackendStrings::get('step_booking_gutenberg_block')['title']);
    }

    public function get_icon()
    {
        return AmeliaElementorWhiteLabelHelper::icon();
    }

    public function get_categories()
    {
        return [ 'amelia-elementor' ];
    }

    protected function register_controls()
    {

        $controls_data = self::amelia_elementor_get_data();

        $this->start_controls_section(
            'amelia_booking_section',
            [
                'label' => '<div class="amelia-elementor-content"><p class="amelia-elementor-content-title">'
                    . AmeliaElementorWhiteLabelHelper::label(BackendStrings::get('step_booking_gutenberg_block')['title'])
                    . '</p><br><p class="amelia-elementor-content-p">'
                    . AmeliaElementorWhiteLabelHelper::label(BackendStrings::get('step_booking_gutenberg_block')['description'])
                    . '</p>',
            ]
        );

        $this->add_control(
            'preselect',
            [
                'label' => BackendStrings::get('filter'),
                'type' => Controls_Manager::SWITCHER,
                'default' => false,
                'label_on' => BackendStrings::get('yes'),
                'label_off' => BackendStrings::get('no'),
            ]
        );

        if ($controls_data['categories'] && sizeof($controls_data['categories']) > 1) {
            $this->add_control(
                'select_category',
                [
                    'label' => BackendStrings::get('select_category'),
                    'type' => Controls_Manager::SELECT2,
                    'multiple' => true,
                    'options' => $controls_data['categories'],
                    'condition' => ['preselect' => 'yes'],
                    'placeholder' => BackendStrings::get('show_all_categories')
                ]
            );
        }

        if ($controls_data['services'] && sizeof($controls_data['services']) > 1) {
            $this->add_control(
                'select_service',
                [
                    'label' => BackendStrings::get('select_service'),
                    'type' => Controls_Manager::SELECT2,
                    'multiple' => true,
                    'options' => $controls_data['services'],
                    'condition' => ['preselect' => 'yes'],
                    'placeholder' => BackendStrings::get('show_all_services'),
                ]
            );
        }

        if ($controls_data['employees'] && sizeof($controls_data['employees']) > 1) {
            $this->add_control(
                'select_employee',
                [
                    'label' => BackendStrings::get('select_employee'),
                    'type' => Controls_Manager::SELECT2,
                    'multiple' => true,
                    'options' => $controls_data['employees'],
                    'condition' => ['preselect' => 'yes'],
                    'placeholder' => BackendStrings::get('show_all_employees'),
                ]
            );
        }

        if ($controls_data['locations'] && sizeof($controls_data['locations']) > 1) {
            $this->add_control(
                'select_location',
                [
                    'label' => BackendStrings::get('select_location'),
                    'type' => Controls_Manager::SELECT2,
                    'multiple' => true,
                    'options' => $controls_data['locations'],
                    'condition' => ['preselect' => 'yes'],
                    'placeholder' => BackendStrings::get('show_all_locations'),
                ]
            );
        }

        if ($controls_data['show']) {
            $this->add_control(
                'select_package',
                [
                    'label' => BackendStrings::get('select_package'),
                    'type' => Controls_Manager::SELECT2,
                    'multiple' => true,
                    'options' => $controls_data['packages'],
                    'condition' => ['preselect' => 'yes'],
                    'placeholder' => BackendStrings::get('show_all_packages'),
                ]
            );
        }

        if ($controls_data['show']) {
            $this->add_control(
                'select_show',
                [
                    'label' => BackendStrings::get('show_all'),
                    'type' => Controls_Manager::SELECT,
                    'options' => $controls_data['show'],
                    'condition' => ['preselect' => 'yes'],
                    'default' => '',
                ]
            );
        }

        $this->add_control(
            'layout',
            [
                'label' => BackendStrings::get('layout_select_label'),
                'type' => Controls_Manager::SELECT,
                'description' => BackendStrings::get('layout_description'),
                'options' => $controls_data['layout_options'],
                'default' => '1',
            ]
        );

        $this->setSharedShortcodeElements($controls_data);

        $this->end_controls_section();
    }
    protected function render(): void
    {
        if (Plugin::$instance->editor->is_edit_mode()) {
            echo AmeliaElementorPreviewHelper::render(
                'sbs-preview.svg',
                'sbs-mobile-preview.svg',
                BackendStrings::get('step_booking_gutenberg_block')['title']
            );
            return;
        }

        $settings = $this->get_settings_for_display();

        // Shortcode is passed to do_shortcode, so every value must be sanitized to prevent breaking out of it
        $toCsvIds = static function ($value): string {
            $vals = is_array($value) ? $value : explode(',', (string) $value);
            $vals = array_filter(array_map('absint', $vals));
            return implode(',', $vals);
        };

        $category = empty($settings['select_category']) ? '' : ' category=' . $toCsvIds($settings['select_category']);
        $service  = empty($settings['select_service']) ? '' : ' service=' . $toCsvIds($settings['select_service']);

        $category_service = empty($settings['select_service']) ? $category : $service;

        $employee = empty($settings['select_employee']) ? '' : ' employee=' . $toCsvIds($settings['select_employee']);
        $location = empty($settings['select_location']) ? '' : ' location=' . $toCsvIds($settings['select_location']);
        $package  = empty($settings['select_package']) ? '' : ' package=' . $toCsvIds($settings['select_package']);

        $show = empty($settings['select_show']) ? '' : ' show=' . sanitize_key((string) $settings['select_show']);

        $layout = empty($settings['layout']) ? '' : ' layout=' . absint($settings['layout']);

        $sharedSortcode = $this->getSharedShortcodeString($settings);

        $shortcode = '[' . AmeliaElementorWhiteLabelHelper::shortcodeTag('stepbooking', 'ameliastepbooking') . $layout . $sharedSortcode;
        if ($settings['preselect']) {
            echo do_shortcode($shortcode . $show . $category_service . $employee . $location . $package . ']');
        } else {
            echo do_shortcode($shortcode . ']');
        }
    }


    public static function amelia_elementor_get_data()
    {
        $data          = GutenbergBlock::getEntitiesData()['data'];
        $elementorData = [];

        $elementorData['categories'] = [];

        foreach ($data['categories'] as $category) {
            $elementorData['categories'][$category['id']] = $category['name'] . ' (id: ' . $category['id'] . ')';
        }

        $elementorData['services'] = [];

        foreach ($data['servicesList'] as $service) {
            if ($service) {
                $elementorData['services'][$service['id']] = $service['name'] . ' (id: ' . $service['id'] . ')';
            }
        }

        $elementorData['employees'] = [];

        foreach ($data['employees'] as $provider) {
            $elementorData['employees'][$provider['id']] = $provider['firstName'] . $provider['lastName'] . ' (id: ' . $provider['id'] . ')';
        }

        $elementorData['locations'] = [];

        foreach ($data['locations'] as $location) {
            $elementorData['locations'][$location['id']] = $location['name'] . ' (id: ' . $location['id'] . ')';
        }

        $elementorData['packages'] = [];

        foreach ($data['packages'] as $package) {
            $elementorData['packages'][$package['id']] = $package['name'] . ' (id: ' . $package['id'] . ')';
        }


        $elementorData['show'] = $data['packages'] ? [
            '' => BackendStrings::get('show_all'),
            'services' => BackendStrings::get('services'),
            'packages' => BackendStrings::get('packages')
        ] : [];

        $elementorData['layout_options'] = [
            '1' => BackendStrings::get('layout_dropdown'),
            '2' => BackendStrings::get('layout_list')
        ];

        self::setSharedShortcodeData($data, $elementorData);

        return $elementorData;
    }
}
