<?php

namespace WPJobBoard\Classes\File;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Uploads that no application uses yet. The browser gets a random token for each upload and sends it with the form.
 */
class PendingUploads
{
    const OPTION_PREFIX = 'wpjobboard_pending_upload_';
    const CLEANUP_HOOK = 'wpjobboard/delete_unused_uploads';

    // The applicant has this long to submit the form after the upload
    const LIFETIME = DAY_IN_SECONDS;

    // Extra time before the file is deleted, so the cleanup never races a submission
    const GRACE = HOUR_IN_SECONDS;

    const CLEANUP_BATCH = 100;
    const CLEANUP_SECONDS = 20;

    // token => record before the claim, for the files of an application that this request did not store yet
    private static $claims = array();

    public function register()
    {
        add_action(self::CLEANUP_HOOK, array($this, 'deleteExpired'));
    }

    /**
     * @return string The token that the form submits, or '' when the record can not be stored
     */
    public static function add($fileName, $formId, $elementId)
    {
        $token = bin2hex(random_bytes(16));
        $stored = self::store($token, array(
            'file'       => $fileName,
            'form_id'    => absint($formId),
            'element_id' => (string)$elementId,
            'time'       => time()
        ));
        if (!$stored) {
            wp_delete_file(self::path($fileName)); // Without a record the cleanup can not find it
            return '';
        }

        // Activation plans this too, but not for an update or for each site of a network
        if (!wp_next_scheduled(self::CLEANUP_HOOK)) {
            wp_schedule_event(time() + HOUR_IN_SECONDS, 'hourly', self::CLEANUP_HOOK);
        }

        return $token;
    }

    /**
     * @return array|false The record, or false when the token is not a usable upload for this form field
     */
    public static function find($token, $formId, $elementId)
    {
        if (!is_string($token) || !preg_match('/^[a-f0-9]{32}$/', $token)) {
            return false;
        }

        $record = self::read($token);
        if (
            !$record ||
            !empty($record['claimed']) ||
            $record['form_id'] !== absint($formId) ||
            $record['element_id'] !== (string)$elementId ||
            $record['time'] < time() - self::LIFETIME ||
            !is_file(self::path($record['file']))
        ) {
            return false;
        }

        return $record;
    }

    /**
     * Take the upload for an application. Only one request can do this for a token. The record stays, marked as
     * claimed, until confirmClaims(): so the cleanup still knows the file if this request dies.
     *
     * @return string File name, or '' when the upload is not usable
     */
    public static function claim($token, $formId, $elementId)
    {
        $record = self::find($token, $formId, $elementId);
        if (!$record || !self::replace($token, $record, self::claimed($record))) {
            return '';
        }

        self::$claims[$token] = $record;
        if (!has_action('shutdown', array(__CLASS__, 'releaseClaims'))) {
            add_action('shutdown', array(__CLASS__, 'releaseClaims'));
        }

        return $record['file'];
    }

    /**
     * The application is stored: the cleanup must not touch its files
     */
    public static function confirmClaims()
    {
        foreach (array_keys(self::$claims) as $token) {
            self::remove($token);
        }
        self::$claims = array();
    }

    /**
     * The request ends without confirmClaims(): let the applicant submit the same files again
     */
    public static function releaseClaims()
    {
        foreach (self::$claims as $token => $record) {
            $isUsed = self::isUsed($record);
            if ($isUsed) {
                self::remove($token); // The error came after the application was stored
            } else if ($isUsed === false) {
                self::replace($token, self::claimed($record), $record);
            }
        }
        self::$claims = array();
    }

    /**
     * Runs every hour. Deletes only files that have a pending record; it never scans the folder. A record that
     * can not be handled now stays for the next run.
     */
    public function deleteExpired()
    {
        global $wpdb;

        $stopAt = time() + self::CLEANUP_SECONDS;
        $lastId = 0;

        do {
            $rows = $wpdb->get_results($wpdb->prepare("SELECT option_id, option_name, option_value FROM {$wpdb->options} WHERE option_name LIKE %s AND option_id > %d ORDER BY option_id ASC LIMIT %d", $wpdb->esc_like(self::OPTION_PREFIX) . '%', $lastId, self::CLEANUP_BATCH)); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- options have no search API

            foreach ($rows as $row) {
                if (time() >= $stopAt) {
                    return;
                }

                $lastId = $row->option_id;
                $record = self::decode($row->option_value);
                if (!$record || $record['time'] + self::LIFETIME + self::GRACE <= time()) {
                    self::deleteUpload(substr($row->option_name, strlen(self::OPTION_PREFIX)), $record);
                }
            }
        } while (count($rows) === self::CLEANUP_BATCH);
    }

    private static function deleteUpload($token, $record)
    {
        if ($record && FileHandler::isPluginFileName($record['file'])) {
            $isUsed = self::isUsed($record);
            if ($isUsed === null) {
                return;
            }
            if (!$isUsed) {
                wp_delete_file(self::path($record['file']));
                if (is_file(self::path($record['file']))) {
                    return;
                }
            }
        }

        self::remove($token);
    }

    /**
     * Does an application have this file? A used upload normally has no record, but an old copy of the options table
     * can come back from a backup, and a request can die after it stored the application.
     *
     * @return bool|null Null when the database gives no answer
     */
    private static function isUsed($record)
    {
        global $wpdb;
        // The random part of the name is enough. Not limited to the form: an application can move to another job.
        $uniqueName = substr($record['file'], 0, strlen('wpf-') + 32);
        $applicationId = $wpdb->get_var($wpdb->prepare("SELECT id FROM {$wpdb->prefix}wjb_applications WHERE form_data_formatted LIKE %s LIMIT 1", '%' . $wpdb->esc_like($uniqueName) . '%')); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- must be the current state
        return $wpdb->last_error ? null : (bool)$applicationId;
    }

    private static function claimed($record)
    {
        return $record + array('claimed' => 1);
    }

    /*
     * The records are rows in the options table, but not through the options API: that keeps every deleted or unknown
     * name in one shared cache entry ("notoptions"), and each upload has a new name.
     */
    private static function store($token, $record)
    {
        global $wpdb;
        return (bool)$wpdb->insert($wpdb->options, array( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- see above
            'option_name'  => self::OPTION_PREFIX . $token,
            'option_value' => wp_json_encode($record),
            'autoload'     => 'no'
        ));
    }

    private static function read($token)
    {
        global $wpdb;
        return self::decode($wpdb->get_var($wpdb->prepare("SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", self::OPTION_PREFIX . $token))); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- see above
    }

    // True for one request only: the row must still have the value that this request read
    private static function replace($token, $from, $to)
    {
        global $wpdb;
        return $wpdb->update($wpdb->options, array('option_value' => wp_json_encode($to)), array('option_name' => self::OPTION_PREFIX . $token, 'option_value' => wp_json_encode($from))) === 1; // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- see above
    }

    private static function remove($token)
    {
        global $wpdb;
        $wpdb->delete($wpdb->options, array('option_name' => self::OPTION_PREFIX . $token)); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- see above
    }

    private static function decode($value)
    {
        $record = json_decode((string)$value, true);
        return (is_array($record) && isset($record['file'], $record['form_id'], $record['element_id'], $record['time'])) ? $record : false;
    }

    private static function path($fileName)
    {
        return FileHandler::getUploadDir()['path'] . '/' . $fileName;
    }
}
