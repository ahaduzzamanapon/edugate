<?php

namespace App\Models;

class Lead_status_logs_model extends Crud_model {

    protected $table = null;

    function __construct() {
        $this->table = 'lead_status_logs';
        parent::__construct($this->table);
    }

    /**
     * Log a lead status change performed by a user.
     */
    function log_status_change($lead_id, $user_id, $from_status_id, $to_status_id) {
        $lead_id = (int)$lead_id;
        $user_id = (int)$user_id;
        $from_status_id = (int)$from_status_id;
        $to_status_id = (int)$to_status_id;

        if (!$lead_id || !$user_id || !$to_status_id || $from_status_id === $to_status_id) {
            return false;
        }

        $data = array(
            "lead_id" => $lead_id,
            "user_id" => $user_id,
            "from_status_id" => $from_status_id,
            "to_status_id" => $to_status_id,
            "changed_at" => get_current_utc_time(),
            "deleted" => 0
        );

        return $this->ci_save($data);
    }

    /**
     * Get per-user summary of handled leads (status changes) with full filtering.
     */
    function get_user_handled_leads_summary($options = array()) {
        $logs_table = $this->db->prefixTable('lead_status_logs');
        $clients_table = $this->db->prefixTable('clients');
        $users_table = $this->db->prefixTable('users');
        $roles_table = $this->db->prefixTable('roles');

        $where = " l.deleted = 0 AND c.deleted = 0 ";

        $date_from = $this->_get_clean_value($options, "date_from");
        $date_to = $this->_get_clean_value($options, "date_to");
        if ($date_from && $date_to) {
            $where .= " AND l.changed_at >= '$date_from 00:00:00' AND l.changed_at <= '$date_to 23:59:59' ";
        } else if ($date_from) {
            $where .= " AND l.changed_at >= '$date_from 00:00:00' ";
        } else if ($date_to) {
            $where .= " AND l.changed_at <= '$date_to 23:59:59' ";
        }

        $user_id = $this->_get_clean_value($options, "user_id");
        if ($user_id) {
            $where .= " AND l.user_id = " . (int)$user_id . " ";
        }

        $role_id = $this->_get_clean_value($options, "role_id");
        if ($role_id) {
            $where .= " AND u.role_id = " . (int)$role_id . " ";
        }

        $status_id = $this->_get_clean_value($options, "status_id");
        if ($status_id) {
            $where .= " AND l.to_status_id = " . (int)$status_id . " ";
        }

        $source_id = $this->_get_clean_value($options, "source_id");
        if ($source_id) {
            $where .= " AND c.lead_source_id = " . (int)$source_id . " ";
        }

        $preferred_country = $this->_get_clean_value($options, "preferred_country");
        if ($preferred_country) {
            $escaped_country = $this->db->escape($preferred_country);
            $where .= " AND c.preferred_country = $escaped_country ";
        }

        $label_id = $this->_get_clean_value($options, "label_id");
        if ($label_id) {
            $where .= " AND FIND_IN_SET('" . (int)$label_id . "', c.labels) ";
        }

        $sql = "SELECT 
                    u.id AS user_id,
                    CONCAT(u.first_name, ' ', u.last_name) AS user_name,
                    u.image,
                    u.is_admin,
                    r.title AS role_title,
                    agg.total_handled_leads,
                    agg.total_status_changes,
                    status_agg.status_total_meta
                FROM $users_table u
                LEFT JOIN $roles_table r ON r.id = u.role_id AND r.deleted = 0
                INNER JOIN (
                    SELECT 
                        l.user_id,
                        COUNT(DISTINCT l.lead_id) AS total_handled_leads,
                        COUNT(l.id) AS total_status_changes
                    FROM $logs_table l
                    INNER JOIN $clients_table c ON c.id = l.lead_id
                    INNER JOIN $users_table u ON u.id = l.user_id
                    WHERE $where
                    GROUP BY l.user_id
                ) AS agg ON agg.user_id = u.id
                LEFT JOIN (
                    SELECT 
                        sub.user_id,
                        GROUP_CONCAT(CONCAT(sub.to_status_id, '_', sub.status_leads)) AS status_total_meta
                    FROM (
                        SELECT 
                            l.user_id,
                            l.to_status_id,
                            COUNT(DISTINCT l.lead_id) AS status_leads
                        FROM $logs_table l
                        INNER JOIN $clients_table c ON c.id = l.lead_id
                        INNER JOIN $users_table u ON u.id = l.user_id
                        WHERE $where
                        GROUP BY l.user_id, l.to_status_id
                    ) AS sub
                    GROUP BY sub.user_id
                ) AS status_agg ON status_agg.user_id = u.id
                WHERE u.deleted = 0 AND u.user_type = 'staff'
                ORDER BY agg.total_handled_leads DESC, user_name ASC";

        return $this->db->query($sql);
    }
}

