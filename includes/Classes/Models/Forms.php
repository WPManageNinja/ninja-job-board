<?php

namespace WPJobBoard\Classes\Models;

use WPJobBoard\Classes\GeneralSettings;
use WPJobBoard\Classes\ArrayHelper;

if (!defined('ABSPATH')) {
    exit;
}

class Forms
{
    /**
     * The plugin stores these settings as arrays. Anything else is not from the plugin.
     */
    private static function storedSettings($formId, $metaKey)
    {
        $settings = get_post_meta($formId, $metaKey, true);
        return is_array($settings) ? $settings : array();
    }

    public static function getForms($args = array(), $with = array())
    {
        $whereArgs = array(
            'post_type' => 'wp_job_board'
        );
        if (!empty($args['author'])) {
            $whereArgs['post_author'] = absint($args['author']);
        }

        $whereArgs = apply_filters('wpjobboard/all_forms_where_args', $whereArgs);

        $formsQuery = wpJobBoardDB()->table('posts')
            ->orderBy('ID', 'DESC')
            ->offset($args['offset'])
            ->whereNotIn('post_status', ['auto-draft'])
            ->limit($args['posts_per_page']);

        foreach ($whereArgs as $key => $where) {
            $formsQuery->where($key, $where);
        }

        if (!empty($args['s'])) {
            $formsQuery->where(function ($q) use ($args) {
                $q->where('post_title', 'LIKE', "%{$args['s']}%");
                $q->orWhere('ID', 'LIKE', "%{$args['s']}%");
                $q->orWhere('post_content', 'LIKE', "%{$args['s']}%");
            });
        }

        $formsQuery->whereNotIn('post_status', ['auto-draft']);

        $total = $formsQuery->count();

        $forms = $formsQuery->get();

        $submissionModel = new Submission();

        foreach ($forms as $form) {
            $form->edit_url = get_edit_post_link($form);
            unset($form->post_password);
            if (in_array('entries_count', $with)) {
                $form->entries_count = $submissionModel->getEntryCountByApplicationStatus($form->ID);
            }
        }

        $forms = apply_filters('wpjobboard/get_all_forms', $forms);

        $lastPage = ceil($total / $args['posts_per_page']);

        return array(
            'forms'     => $forms,
            'total'     => $total,
            'last_page' => $lastPage
        );
    }

    public static function getTotalCount()
    {
        return wpJobBoardDB()->table('posts')
            ->where('post_type', 'wp_job_board')
            ->whereNotIn('post_status', ['auto-draft'])
            ->count();
    }

    /**
     * @param int $authorId Only the forms of this user; 0 = all forms
     */
    public static function getAllAvailableForms($authorId = 0)
    {
        $query = wpJobBoardDB()->table('posts')
            ->select(array('ID', 'post_title'))
            ->where('post_type', 'wp_job_board')
            ->whereNotIn('post_status', ['auto-draft'])
            ->orderBy('ID', 'DESC');

        if ($authorId) {
            $query->where('post_author', $authorId);
        }

        return $query->get();
    }

    public static function create($data)
    {
        $data['post_type'] = 'wp_job_board';
        if (!isset($data['post_status'])) {
            $data['post_status'] = 'draft';
        }

        $id = wp_insert_post($data);
        return $id;
    }

    public static function update($formId, $data)
    {
        $data['ID'] = $formId;
        $data['post_type'] = 'wp_job_board';
        if (!isset($data['post_status'])) {
            $data['post_status'] = 'publish';
        }
        return wp_update_post($data);
    }

    public static function getButtonSettings($formId)
    {
        $settings = self::storedSettings($formId, 'wpjobboard_submit_button_settings');
        $buttonDefault = array(
            'button_text'     => __('Apply', 'ninja-job-board'),
            'processing_text' => __('Please wait…', 'ninja-job-board'),
            'button_style'    => 'wpjb_default_btn',
            'css_class'       => ''
        );

        return wp_parse_args($settings, $buttonDefault);
    }

    public static function getForm($formId)
    {
        $form = get_post($formId, 'OBJECT');
        if (!$form || $form->post_type != 'wp_job_board') {
            return false;
        }
        return $form;
    }

    /**
     * A password-protected job: no application form, uploads or applications before the visitor enters the password.
     * The block editor preview has no password cookie, so there the right to edit the job is enough.
     */
    public static function needsPassword($formId)
    {
        if (!post_password_required($formId)) {
            return false;
        }
        $isEditorPreview = defined('REST_REQUEST') && REST_REQUEST;
        return !($isEditorPreview && current_user_can('edit_post', $formId));
    }

    public static function getFormattedElements($formId)
    {
        $elements = Forms::getBuilderSettings($formId);
        $formattedElements = array(
            'input' => array()
        );
        foreach ($elements as $element) {
            $formattedElements[$element['group']][$element['id']] = array(
                'options' => $element['field_options'],
                'type'    => $element['type'],
                'id'      => $element['id'],
                'label'   => ArrayHelper::get($element['field_options'], 'label')
            );
        }

        return $formattedElements;
    }

    public static function getFormInputLabels($formId)
    {
        $elements = self::storedElements($formId);
        $formLabels = array();
        foreach ($elements as $element) {
            if ($element['group'] == 'input') {
                $elementId = ArrayHelper::get($element, 'id');
                if (!$label = ArrayHelper::get($element, 'field_options.admin_label')) {
                    $label = ArrayHelper::get($element, 'field_options.label');
                }
                if (!$label) {
                    $label = $elementId;
                }
                $formLabels[$elementId] = $label;
            }
        }
        return (object)$formLabels;
    }

    public static function getConfirmationSettings($formId)
    {
        $confirmationSettings = self::storedSettings($formId, 'jobboard_confirmation_settings');
        $defaultSettings = array(
            'confirmation_type'    => 'custom',
            'redirectTo'           => 'samePage',
            'customUrl'            => '',
            'messageToShow'        => __('Form has been successfully submitted', 'ninja-job-board'),
            'samePageFormBehavior' => 'hide_form',
        );
        return wp_parse_args($confirmationSettings, $defaultSettings);
    }

    public static function getEditorShortCodes($formId, $html = true)
    {
        $builderSettings = self::storedElements($formId);
        if (!$builderSettings) {
            return array();
        }
        $formattedShortcodes = array(
            'input' => array(
                'title'      => __('Custom input items', 'ninja-job-board'),
                'shortcodes' => array()
            )
        );


        foreach ($builderSettings as $element) {
            $elementId = ArrayHelper::get($element, 'id');
            if ($element['group'] == 'input') {
                $formattedShortcodes['input']['shortcodes']['{input.' . $elementId . '}'] = self::getLabel($element);
            }
        }

        $items = [$formattedShortcodes['input']];

        $submissionItem = array(
            'title'      => __('Application fields', 'ninja-job-board'),
            'shortcodes' => array(
                '{submission.id}'              => __('Submission ID', 'ninja-job-board'),
                '{submission.submission_hash}' => __('Submission Hash ID', 'ninja-job-board'),
                '{submission.applicant_name}'  => __('Applicant Name', 'ninja-job-board'),
                '{submission.applicant_email}' => __('Applicant Email', 'ninja-job-board'),
            )
        );

        if ($html) {
            $submissionItem['shortcodes']['{submission.all_input_field_html}'] = __('All input field html', 'ninja-job-board');
        }


        $items[] = $submissionItem;
        return $items;
    }

    /**
     * The valid form fields as they are stored. Loads no components, so code on the
     * wpjobboard/form_components filter can use the field labels.
     */
    private static function storedElements($formId)
    {
        $elements = array();
        foreach (self::storedSettings($formId, 'wpjobboard_application_builder_settings') as $element) {
            if (!is_array($element) || empty($element['type']) || !is_string($element['type'])) {
                continue;
            }
            // This comes only from the registered components
            unset($element['editor_elements']);
            $elements[] = $element + array('id' => '', 'group' => '');
        }
        return $elements;
    }

    public static function getBuilderSettings($formId)
    {
        $allElements = GeneralSettings::getComponents();
        $parsedElements = array();

        foreach (self::storedElements($formId) as $element) {
            if (!empty($allElements[$element['type']])) {
                $componentElement = $allElements[$element['type']];
                $fieldOption = ArrayHelper::get($element, 'field_options');
                if ($fieldOption) {
                    $componentElement['field_options'] = $fieldOption;
                }
                $componentElement['id'] = ArrayHelper::get($element, 'id');
                $element = $componentElement;
            }
            $parsedElements[] = $element;
        }
        return $parsedElements;
    }

    public static function deleteForm($formID)
    {
        wp_delete_post($formID, true);
        return true;
    }

    private static function getLabel($element)
    {
        $elementId = ArrayHelper::get($element, 'id');
        if (!$label = ArrayHelper::get($element, 'field_options.admin_label')) {
            $label = ArrayHelper::get($element, 'field_options.label');
        }
        if (!$label) {
            $label = $elementId;
        }
        return $label;
    }

    public static function getDesignSettings($formId)
    {
        $settings = self::storedSettings($formId, 'wpjobboard_form_design_settings');
        $defaults = array(
            'labelPlacement'         => 'top',
            'asteriskPlacement'      => 'none',
            'submit_button_position' => 'left',
            'extra_styles'           => array(
                'wpjb_default_form_styles' => 'yes',
                'wpjb_bold_labels'         => 'no'
            )
        );
        return wp_parse_args($settings, $defaults);
    }

    public static function getSchedulingSettings($formId)
    {
        $settings = self::storedSettings($formId, 'wpjb_form_scheduling_settings');
        $defaults = array(
            'limitNumberOfEntries'     => array(
                'status'                     => 'no',
                'limit_type'                 => 'total',
                'number_of_entries'          => 100,
                'limit_application_statuses' => array(),
                'limit_exceeds_message'      => __('The maximum number of applications has been reached. Please check back later.', 'ninja-job-board')
            ),
            'scheduleForm'             => array(
                'status'               => 'no',
                'start_date'           => gmdate('Y-m-d H:i:s'),
                'end_date'             => '',
                'before_start_message' => __('The application period has not started yet. Please check back later.', 'ninja-job-board'),
                'expire_message'       => __('The application period has ended.', 'ninja-job-board')
            ),
            'requireLogin'             => array(
                'status'  => 'no',
                'message' => __('You need to log in to submit this form.', 'ninja-job-board')
            ),
            'restriction_applied_type' => 'hide_form'
        );
        return wp_parse_args($settings, $defaults);
    }

    public static function getExpirationDateTime($formId)
    {
        $settings = self::storedSettings($formId, 'wpjb_form_scheduling_settings');

        if (ArrayHelper::get($settings, 'scheduleForm.status') == 'yes') {
            $timeSchedule = ArrayHelper::get($settings, 'scheduleForm');
            if ($timeSchedule['end_date']) {
                return $timeSchedule['end_date'];
            }
        }

        return false;
    }
}
