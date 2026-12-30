<?php

namespace WPJobBoard\Classes;

use WPJobBoard\Classes\Models\Forms;

if (!defined('ABSPATH')) {
    exit;
}

class PostType
{

    private $postTypeName = 'wp_job_board';

    // Form settings that only the plugin's own screens may write
    const SETTINGS_META_KEYS = array(
        'wpjobboard_application_builder_settings',
        'wpjobboard_submit_button_settings',
        'jobboard_confirmation_settings',
        'wpjobboard_form_design_settings',
        'wpjb_email_notifications',
        'wpjb_form_scheduling_settings',
        'wpjobboard_show_title_description',
        'application_start_timestamp',
        'application_end_timestamp'
    );

    /**
     * The plugin permissions that grant each WordPress capability for jobs (see grantJobCaps).
     * WordPress adds the "others" and "published" capabilities itself, so an "own" permission stays on own jobs.
     */
    const CAP_PERMISSIONS = array(
        'create_wpjb_jobs'           => array('wpjb_can_add_form'),
        'edit_wpjb_jobs'             => array('wpjb_can_add_form', 'wpjb_can_edit_own_form', 'wpjb_can_edit_all_forms'),
        'publish_wpjb_jobs'          => array('wpjb_can_add_form', 'wpjb_can_edit_own_form', 'wpjb_can_edit_all_forms'),
        'edit_published_wpjb_jobs'   => array('wpjb_can_add_form', 'wpjb_can_edit_own_form', 'wpjb_can_edit_all_forms'),
        'edit_others_wpjb_jobs'      => array('wpjb_can_edit_all_forms'),
        'edit_private_wpjb_jobs'     => array('wpjb_can_edit_all_forms'),
        'read_private_wpjb_jobs'     => array('wpjb_can_edit_all_forms', 'wpjb_can_delete_all_forms'),
        'delete_wpjb_jobs'           => array('wpjb_can_delete_own_created_forms', 'wpjb_can_delete_all_forms'),
        'delete_published_wpjb_jobs' => array('wpjb_can_delete_own_created_forms', 'wpjb_can_delete_all_forms'),
        'delete_others_wpjb_jobs'    => array('wpjb_can_delete_all_forms'),
        'delete_private_wpjb_jobs'   => array('wpjb_can_delete_all_forms'),
        'assign_wpjb_job_terms'      => array('wpjb_can_add_form', 'wpjb_can_edit_own_form', 'wpjb_can_edit_all_forms')
    );

    public function __construct()
    {
        add_action('init', array($this, 'register'));

        $this->protectSettingsMeta();

        add_filter('user_has_cap', array($this, 'grantJobCaps'), 10, 4);

        add_filter('the_content', array($this, 'pushApplicationForm'), 10, 2);

        add_action('delete_post', array($this, 'maybeDeleteAssociateData'));

        add_action('add_meta_boxes', array($this, 'registerMetaBox'));
        add_action('save_post_' . $this->postTypeName, array($this, 'saveMetaData'));

    }

    public function register()
    {
        $labels = [
            'name'          => __('Jobs', 'ninja-job-board'),
            'singular_name' => __('Job', 'ninja-job-board'),
            'add_new'       => __('Add new job', 'ninja-job-board'),
            'edit_item'     => __('Edit job', 'ninja-job-board'),
            'view_item'     => __('View job', 'ninja-job-board'),
            'view_items'    => __('View job posts', 'ninja-job-board'),
            'search_items'  => __('Search jobs', 'ninja-job-board'),
            'not_found'     => __('No jobs found.', 'ninja-job-board'),
        ];

        $postSlug = apply_filters('wpjobboard/job_slug', 'wpjb-jobs');

        $args = array(
            'labels'             => $labels,
            'publicly_queryable' => true,
            'show_in_menu'       => false,
            // Own capabilities, which no WordPress role has: the plugin permissions grant them (grantJobCaps).
            'capability_type'    => array('wpjb_job', 'wpjb_jobs'),
            'capabilities'       => array('create_posts' => 'create_wpjb_jobs'),
            'map_meta_cap'       => true,
            'public'             => true,
            'show_in_admin_bar'  => false,
            'has_archive'        => true,
            'supports'           => [
                'title',
                'editor',
                'thumbnail',
                // Needed for the job fields (registered post meta) to reach the block editor over REST
                'custom-fields'
            ],
            'show_in_rest'       => true,
            'rewrite'            => array('slug' => $postSlug),
        );
        register_post_type($this->postTypeName, $args);

        $this->registerJobCategories();
        $this->registerJobMeta();
    }

    public function registerJobCategories()
    {
        $labels = array(
            'name'              => _x('Job Category', 'taxonomy general name', 'ninja-job-board'),
            'singular_name'     => _x('Job Category', 'taxonomy singular name', 'ninja-job-board'),
            'search_items'      => __('Search Job Categories', 'ninja-job-board'),
            'all_items'         => __('All Job Categories', 'ninja-job-board'),
            'parent_item'       => __('Parent Job Category', 'ninja-job-board'),
            'parent_item_colon' => __('Parent Job Category:', 'ninja-job-board'),
            'edit_item'         => __('Edit Job Category', 'ninja-job-board'),
            'update_item'       => __('Update Job Category', 'ninja-job-board'),
            'add_new_item'      => __('Add New Job Category', 'ninja-job-board'),
            'new_item_name'     => __('New Job Category Name', 'ninja-job-board'),
            'menu_name'         => __('Job Category', 'ninja-job-board'),
        );

        $categorySlug = apply_filters('wpjobboard/job_category_slug', 'wpjb-job-categories');

        $args = array(
            // Categories are shared by all jobs, so an "own" permission can assign them but not change them
            'capabilities'      => array(
                'manage_terms' => 'edit_others_wpjb_jobs',
                'edit_terms'   => 'edit_others_wpjb_jobs',
                'delete_terms' => 'edit_others_wpjb_jobs',
                'assign_terms' => 'assign_wpjb_job_terms'
            ),
            'hierarchical'      => true,
            'labels'            => $labels,
            'show_ui'           => true,
            'show_admin_column' => false,
            'query_var'         => true,
            'show_in_rest'      => true,
            'rewrite'           => array('slug' => $categorySlug),
        );

        register_taxonomy('wpjb-job-categories', array($this->postTypeName), $args);
    }

    public function registerJobMeta()
    {
        $fields = array(
            'job_location'       => 'sanitize_text_field',
            'job_vacancies'      => function ($value) {
                return ($value === '' || $value === null) ? '' : (string)absint($value);
            },
            'job_experince_text' => 'sanitize_text_field',
            'job_type'           => function ($value) {
                $value = sanitize_key($value);
                return ($value && isset(GeneralSettings::getJobTypes()[$value])) ? $value : '';
            }
        );

        foreach ($fields as $key => $sanitize) {
            register_post_meta($this->postTypeName, $key, array(
                'type'              => 'string',
                'single'            => true,
                'default'           => '',
                'show_in_rest'      => true,
                'sanitize_callback' => $sanitize,
                'auth_callback'     => function ($allowed, $metaKey, $postId) {
                    return current_user_can('edit_post', $postId);
                }
            ));
        }
    }

    /**
     * Grant the job capabilities from the plugin permissions. Nothing is stored in roles or users.
     *
     * @param array    $allCaps Capabilities the user has
     * @param array    $caps    Capabilities this check needs
     * @param array    $args
     * @param \WP_User $user
     */
    public function grantJobCaps($allCaps, $caps, $args, $user)
    {
        static $checking = array();

        // Runs on every capability check of every plugin: another capability costs one isset
        foreach ((array)$caps as $cap) {
            if (!is_string($cap) || !isset(self::CAP_PERMISSIONS[$cap])) {
                continue;
            }

            // Another plugin can map one of our permissions back to this capability: that would never end
            $key = $user->ID . '|' . $cap;
            if (isset($checking[$key])) {
                continue;
            }

            $permissions = array_merge(array('manage_options', 'wpjb_full_access'), self::CAP_PERMISSIONS[$cap]);
            if ($cap === 'assign_wpjb_job_terms') {
                // The block editor shows job categories in previews only with this capability. It changes no job
                // by itself: that also needs edit access to the job.
                $permissions[] = 'edit_posts';
            }

            // has_cap() and not $allCaps, because other plugins can grant a permission through a filter.
            // It comes back here once, for a capability that is not ours.
            $checking[$key] = true;
            try {
                foreach ($permissions as $permission) {
                    if ($user->has_cap($permission)) {
                        $allCaps[$cap] = true;
                        break;
                    }
                }
            } finally {
                unset($checking[$key]);
            }
        }

        return $allCaps;
    }

    /**
     * Only the settings screens of the plugin write the form settings. They do not use these capabilities.
     */
    private function protectSettingsMeta()
    {
        foreach (self::SETTINGS_META_KEYS as $metaKey) {
            add_filter('auth_post_meta_' . $metaKey . '_for_' . $this->postTypeName, '__return_false');
        }
    }

    public function pushApplicationForm($content)
    {
        if (!is_singular('wp_job_board')) {
            return $content;
        }
        global $post;

        // A job that places the blocks (or the shortcode) itself does not get the automatic copies
        if (!has_block('ninja-job-board/job-details', $post)) {
            $jobMetaHtml = self::renderJobMeta($post);
            if ($jobMetaHtml) {
                $content = $jobMetaHtml . $content;
            }
        }

        if (has_block('ninja-job-board/application-form', $post) || has_shortcode($post->post_content, 'wp_job_form')) {
            return $content;
        }

        // WordPress already shows the password form in place of the content
        if (Forms::needsPassword($post->ID)) {
            return $content;
        }

        $formRenderer = new \WPJobBoard\Classes\Builder\Render();
        $form = $formRenderer->render($post->ID, false);

        if (!$form) {
            return $content;
        }

        $applyText = __('Apply for this position', 'ninja-job-board');
        $contentBtn = '<div class="wpjb_job_application_wrapper"><div class="wpjb_job_apply"><button class="btn wpjb_job_apply_btn">' . esc_html($applyText) . '</button></div><div style="display: none;" class="wpjb_job_form_wrapper">' . $form . '</div></div>';

        return $content . $contentBtn;
    }

    /**
     * @param array|null $fields Items to show: type, location, vacancies, experience, posted. Null = all
     */
    public static function renderJobMeta($post, $fields = null)
    {
        $show = function ($field) use ($fields) {
            return $fields === null || in_array($field, (array)$fields, true);
        };
        $postId  = $post->ID;
        $location = get_post_meta($postId, 'job_location', true);
        $vacancies = get_post_meta($postId, 'job_vacancies', true);
        $experinceText = get_post_meta($postId, 'job_experince_text', true);

        $jobType = GeneralSettings::getJobTypeName(get_post_meta($postId, 'job_type', true));


        /* translators: %s: human readable time difference */
        $display_date = sprintf( esc_html__( '%s ago', 'ninja-job-board' ), human_time_diff( get_post_time( 'U', true, $post ), time() ) );

        $html = '<ul class="wpjb_job_meta">';
        if($jobType && $show('type')) {
            $html .= '<li class="wpjb_job_type">' . esc_html($jobType) . '</li>';
        }
        if($location && $show('location')) {
            $html .= '<li class="wpjb_job_location"><img alt="" class="wpjb_meta_icon" src="' . esc_url(WPJOBBOARD_URL . 'assets/images/map.svg') . '" />' . esc_html($location) . '</li>';
        }
        if($vacancies && $show('vacancies')) {
            /* translators: %s: number of vacancies */
            $vacanciesText = sprintf(_n('Vacancy: %s', 'Vacancies: %s', intval($vacancies), 'ninja-job-board'), $vacancies);
            $html .= '<li class="wpjb_job_vacancies"><img alt="" class="wpjb_meta_icon" src="' . esc_url(WPJOBBOARD_URL . 'assets/images/people.svg') . '" />' . esc_html($vacanciesText) . '</li>';
        }
        if($experinceText && $show('experience')) {
            $html .= '<li class="wpjb_job_exp_text"><img alt="" class="wpjb_meta_icon" src="' . esc_url(WPJOBBOARD_URL . 'assets/images/exp.svg') . '" />' . esc_html($experinceText) . '</li>';
        }

        if ($show('posted')) {
            $html .= '<li class="wpjb_job_time"><img alt="" class="wpjb_meta_icon" src="' . esc_url(WPJOBBOARD_URL . 'assets/images/time.svg') . '" /><time datetime="' . esc_attr( get_post_time( 'Y-m-d', false, $post ) ) . '">' . wp_kses_post( $display_date ) . '</time></li>';
        }

        $html .= '</ul>';

        $html .= self::getMetaCSS();
        return $html;
    }

    private static function getMetaCSS()
    {
        ob_start();
        ?>
            <style type="text/css">
                .wpjb_meta_icon {
                    display: inline-block;
                    width: 16px;
                    height: 16px;
                    opacity: .7;
                }
                /* Only the vertical margins: block themes center the list with auto side margins */
                ul.wpjb_job_meta {
                    display: flex;
                    flex-wrap: wrap;
                    align-items: center;
                    gap: 8px 18px;
                    list-style: none;
                    margin-top: 10px !important;
                    margin-bottom: 24px !important;
                    padding: 0;
                    font-size: .95em;
                }
                ul.wpjb_job_meta li {
                    display: inline-flex;
                    align-items: center;
                    gap: 6px;
                    margin: 0;
                    padding: 0;
                }
                ul.wpjb_job_meta li.wpjb_job_type {
                    padding: 2px 12px;
                    border-radius: 999px;
                    background-color: #EBF1FF;
                    color: #335CFF;
                    font-weight: 500;
                }
            </style>
        <?php
        return ob_get_clean();
    }

    public function maybeDeleteAssociateData($postId)
    {
        if ($this->postTypeName != get_post_type($postId)) {
            return;
        }

        // Remove the uploaded files of each application first (see Privacy::deleteApplicationFiles)
        $applicationIds = wpJobBoardDB()->table('wjb_applications')
            ->select(array('id'))
            ->where('form_id', $postId)
            ->get();
        foreach ($applicationIds as $application) {
            do_action('wpjobboard/before_delete_submission', $application->id, $postId);
        }

        wpJobBoardDB()->table('wjb_applications')
            ->where('form_id', $postId)
            ->delete();

        wpJobBoardDB()->table('wjb_application_activities')
            ->where('form_id', $postId)
            ->delete();
    }

    public function registerMetaBox()
    {
        add_meta_box(
            'wpjobboard_metabox_job_info',
            esc_html__('Job Info', 'ninja-job-board'),
            array($this, 'renderJobMetaBox'),
            $this->postTypeName,
            'normal',
            'core',
            // The block editor shows these fields in its own Job details panel
            array('__back_compat_meta_box' => true)
        );
    }

    public function renderJobMetaBox($post)
    {
        $location = get_post_meta($post->ID, 'job_location', true);
        $vacancies = get_post_meta($post->ID, 'job_vacancies', true);
        $experinceText = get_post_meta($post->ID, 'job_experince_text', true);
        $jobType = get_post_meta($post->ID, 'job_type', true);
        $availableJobTypes = GeneralSettings::getJobTypes();
        ?>
        <input type="hidden" name="wpjobboard_job_meta" value="1"/>
        <?php wp_nonce_field('wpjobboard_save_job_meta', 'wpjobboard_job_meta_nonce'); ?>
        <div class="wpjb_meta_field">
            <label><?php esc_html_e('Location', 'ninja-job-board');?></label>
            <div class="wpjb_input_container">
                <input placeholder="<?php esc_attr_e('Location', 'ninja-job-board'); ?>" type="text" value="<?php echo esc_attr($location); ?>"
                       name="wpjobboard_job_meta_values[job_location]"/>
            </div>
        </div>
        <div class="wpjb_meta_field">
            <label><?php esc_html_e('Number of vacancies', 'ninja-job-board');?></label>
            <div class="wpjb_input_container">
                <input placeholder="<?php esc_attr_e('Number of vacancies', 'ninja-job-board'); ?>" type="number" value="<?php echo esc_attr($vacancies); ?>"
                       name="wpjobboard_job_meta_values[job_vacancies]"/>
            </div>
        </div>
        <div class="wpjb_meta_field">
            <label><?php esc_html_e('Experience Year Requirement', 'ninja-job-board');?> </label>
            <div class="wpjb_input_container">
                <input placeholder="<?php esc_attr_e('For example: 1-2 years', 'ninja-job-board'); ?>" type="text" value="<?php echo esc_attr($experinceText); ?>"
                       name="wpjobboard_job_meta_values[job_experince_text]"/>
            </div>
        </div>
        <div class="wpjb_meta_field">
            <label><?php esc_html_e('Job Type', 'ninja-job-board');?> </label>
            <div class="wpjb_input_container">
                <select name="wpjobboard_job_meta_values[job_type]">
                    <option value=""><?php esc_html_e('Select Job Type', 'ninja-job-board'); ?></option>
                    <?php foreach ($availableJobTypes as $type => $label): ?>
                    <option <?php selected($jobType, $type); ?> value="<?php echo esc_attr($type); ?>"><?php echo esc_html($label); ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
        </div>
        <?php
    }

    public function saveMetaData($postId)
    {
        if (empty($_POST['wpjobboard_job_meta']) || empty($_POST['wpjobboard_job_meta_nonce'])) {
            return;
        }

        if (!wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['wpjobboard_job_meta_nonce'])), 'wpjobboard_save_job_meta')) {
            return;
        }

        if ((defined('DOING_AUTOSAVE') && DOING_AUTOSAVE) || !current_user_can('edit_post', $postId)) {
            return;
        }

        $metaValues = isset($_POST['wpjobboard_job_meta_values']) ? wpJobBoardSanitizeText(wp_unslash($_POST['wpjobboard_job_meta_values'])) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- sanitized by wpJobBoardSanitizeText()
        if (!is_array($metaValues)) {
            return;
        }

        $allowedKeys = array('job_location', 'job_vacancies', 'job_experince_text', 'job_type');
        foreach ($allowedKeys as $metaKey) {
            if (!isset($metaValues[$metaKey]) || !is_string($metaValues[$metaKey])) {
                continue;
            }
            $value = $metaValues[$metaKey];
            if ($metaKey == 'job_vacancies') {
                $value = ($value === '') ? '' : absint($value);
            } else if ($metaKey == 'job_type' && $value && !isset(GeneralSettings::getJobTypes()[$value])) {
                continue;
            }
            update_post_meta($postId, $metaKey, $value);
        }
    }
}
