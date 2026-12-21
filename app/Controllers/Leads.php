<?php

namespace App\Controllers;

use App\Libraries\Excel_import;

class Leads extends Security_Controller {

    use Excel_import;

    private $lead_statuses_id_by_title = array();
    private $lead_sources_id_by_title = array();
    private $lead_owners_id_by_name = array();

    function __construct() {
        parent::__construct();

        //check permission to access this module
        $this->init_permission_checker("lead");
    }

    private function validate_lead_access($lead_id) {
        if (!$this->can_access_this_lead($lead_id)) {
            if ($this->request->isAJAX()) {
                echo json_encode(array("success" => false, 'message' => app_lang('no_permission_to_access_this_lead') ?: "You do not have permission to access this lead."));
                exit;
            } else {
                app_redirect("forbidden");
            }
        }
    }

    private function _validate_leads_report_access() {
        if (!$this->login_user->is_admin && $this->access_type != "all") {
            app_redirect("forbidden");
        }
    }

    /* load leads list view */

    function index($status_id = 0) {
        $this->access_only_allowed_members();
        $this->check_module_availability("module_lead");
        validate_numeric_value($status_id);

        $view_data["custom_field_headers"] = $this->Custom_fields_model->get_custom_field_headers_for_table("leads", $this->login_user->is_admin, $this->login_user->user_type);
        $view_data["custom_field_filters"] = $this->Custom_fields_model->get_custom_field_filters("leads", $this->login_user->is_admin, $this->login_user->user_type);

        $lead_role_permissions_model = model("App\Models\Lead_role_permissions_model");
        $allowed_status_ids = $lead_role_permissions_model->get_allowed_view_status_ids($this->login_user);

        $all_statuses = $this->Lead_status_model->get_details()->getResult();
        if ($allowed_status_ids !== null) {
            $filtered_statuses = array();
            foreach ($all_statuses as $st) {
                if (in_array((int)$st->id, $allowed_status_ids)) {
                    $filtered_statuses[] = $st;
                }
            }
            $view_data['lead_statuses'] = $filtered_statuses;
        } else {
            $view_data['lead_statuses'] = $all_statuses;
        }

        // Prepare transition map for each status
        $status_transition_map = array();
        $is_admin = $this->login_user->is_admin ? true : false;
        $statuses_by_id = array();
        foreach ($all_statuses as $st) {
            $statuses_by_id[(int)$st->id] = $st;
        }

        foreach ($all_statuses as $st) {
            $from_id = (int)$st->id;
            $options_for_status = array();

            if ($is_admin) {
                foreach ($all_statuses as $target_st) {
                    $options_for_status[] = array("id" => (int)$target_st->id, "text" => $target_st->title);
                }
            } else {
                $allowed_move_ids = $lead_role_permissions_model->get_allowed_move_status_ids($this->login_user, $from_id);

                if ($allowed_move_ids === null) {
                    $target_pool = ($allowed_status_ids !== null) ? $filtered_statuses : $all_statuses;
                    foreach ($target_pool as $target_st) {
                        $options_for_status[] = array("id" => (int)$target_st->id, "text" => $target_st->title);
                    }
                } else {
                    if (isset($statuses_by_id[$from_id])) {
                        $options_for_status[] = array("id" => $from_id, "text" => $statuses_by_id[$from_id]->title);
                    }
                    foreach ($allowed_move_ids as $to_id) {
                        if ((int)$to_id !== $from_id && isset($statuses_by_id[(int)$to_id])) {
                            $options_for_status[] = array("id" => (int)$to_id, "text" => $statuses_by_id[(int)$to_id]->title);
                        }
                    }
                }
            }

            $status_transition_map[$from_id] = $options_for_status;
        }

        $view_data['status_transition_map'] = $status_transition_map;

        $view_data['lead_sources'] = $this->Lead_source_model->get_details()->getResult();
        $view_data['owners_dropdown'] = $this->_get_owners_dropdown("filter");
        $view_data['labels_dropdown'] = json_encode($this->make_labels_dropdown("client", "", true));

        $lead_countries_model = model("App\Models\Lead_countries_model");
        $view_data['countries_filter_dropdown'] = $lead_countries_model->get_country_filter_dropdown();

        $view_data['selected_status_id'] = clean_data($status_id);

        return $this->template->rander("leads/index", $view_data);
    }

    /* load lead add/edit modal */

    function modal_form() {
        $lead_id = $this->request->getPost('id');
        validate_numeric_value($lead_id);

        $this->validate_lead_access($lead_id);
        $view_data = $this->make_lead_modal_form_data($lead_id);
        return $this->template->view('leads/modal_form', $view_data);
    }

    private function make_lead_modal_form_data($lead_id = 0) {
        $this->access_only_allowed_members();

        $this->validate_submitted_data(array(
            "id" => "numeric"
        ));

        $view_data['label_column'] = "col-md-3";
        $view_data['field_column'] = "col-md-9";

        $view_data["view"] = $this->request->getPost('view'); //view='details' needed only when loding from the lead's details view
        $view_data['model_info'] = $this->Clients_model->get_one($lead_id);
        $view_data["currency_dropdown"] = $this->_get_currency_dropdown_select2_data();
        $view_data["owners_dropdown"] = $this->_get_owners_dropdown();

        $lead_role_permissions_model = model("App\Models\Lead_role_permissions_model");
        $allowed_status_ids = $lead_role_permissions_model->get_allowed_view_status_ids($this->login_user);
        $all_statuses = $this->Lead_status_model->get_details()->getResult();

        if ($lead_id && $view_data['model_info']->lead_status_id && !$this->login_user->is_admin) {
            $current_status_id = (int)$view_data['model_info']->lead_status_id;
            $filtered_statuses = array();
            foreach ($all_statuses as $st) {
                if ((int)$st->id === $current_status_id || $lead_role_permissions_model->can_transition($this->login_user, $current_status_id, (int)$st->id)) {
                    $filtered_statuses[] = $st;
                }
            }
            $view_data['statuses'] = $filtered_statuses;
        } else if (!$lead_id && !$this->login_user->is_admin) {
            $allowed_create_ids = $lead_role_permissions_model->get_allowed_create_status_ids($this->login_user);
            if ($allowed_create_ids !== null) {
                $filtered_statuses = array();
                foreach ($all_statuses as $st) {
                    if (in_array((int)$st->id, $allowed_create_ids)) {
                        $filtered_statuses[] = $st;
                    }
                }
                $view_data['statuses'] = $filtered_statuses;
            } else {
                $view_data['statuses'] = $all_statuses;
            }
        } else if ($allowed_status_ids !== null) {
            $filtered_statuses = array();
            foreach ($all_statuses as $st) {
                if (in_array((int)$st->id, $allowed_status_ids)) {
                    $filtered_statuses[] = $st;
                }
            }
            $view_data['statuses'] = $filtered_statuses;
        } else {
            $view_data['statuses'] = $all_statuses;
        }

        $view_data['sources'] = $this->Lead_source_model->get_details()->getResult();

        //prepare groups dropdown list
        $view_data['groups_dropdown'] =  $this->Client_groups_model->get_id_and_text_dropdown(array("title"));

        //prepare label suggestions
        $view_data['label_suggestions'] = $this->make_labels_dropdown("client", $view_data['model_info']->labels);

        $team_members_dropdown = $this->Users_model->get_id_and_text_dropdown(array("first_name", "last_name"), array("deleted" => 0, "status" => "active", "user_type" => "staff"));
        $view_data['team_members_dropdown'] = json_encode($team_members_dropdown);

        //get countries dropdown for preferred country
        $view_data['countries_dropdown'] = $this->Lead_countries_model->get_country_dropdown_list();

        //populate email from primary contact if not in clients table
        if ($lead_id && empty($view_data['model_info']->email)) {
            $primary_contact_id = $this->Clients_model->get_primary_contact($lead_id);
            if ($primary_contact_id) {
                $contact_user = $this->Users_model->get_one($primary_contact_id);
                if ($contact_user && $contact_user->email) {
                    $view_data['model_info']->email = $contact_user->email;
                }
            }
        }

        //get custom fields
        $view_data["custom_fields"] = $this->Custom_fields_model->get_combined_details("leads", $lead_id, $this->login_user->is_admin, $this->login_user->user_type)->getResult();

        return $view_data;
    }

    //get owners dropdown
    //owner will be team member
    private function _get_owners_dropdown($view_type = "") {
        $blank_option_text = "";
        if ($view_type == "filter") {
            $blank_option_text = "- " . app_lang("owner") . " -";
        }

        $options = array("status" => "active", "user_type" => "staff");
        if (get_array_value($this->login_user->permissions, "hide_team_members_list_from_dropdowns") == "1") {
            $options["id"] = $this->login_user->id;
        }

        return $this->Users_model->get_id_and_text_dropdown(
            array("first_name", "last_name"),
            $options,
            $blank_option_text,
            "id"
        );
    }

    private function _get_sources_dropdown() {

        $sources = $this->Lead_source_model->get_details()->getResult();

        $dropdown = array(array("id" => "", "text" => "- " . app_lang("source") . " -"));
        foreach ($sources as $source) {
            $dropdown[] = array("id" => $source->id, "text" => $source->title);
        }

        return $dropdown;
    }

    /* check duplicate phone and email for leads (AJAX) */
    function check_duplicate() {
        $phone = $this->request->getPost('phone');
        $email = $this->request->getPost('email');
        $client_id = $this->request->getPost('client_id');

        $result = $this->_check_duplicate($phone, $email, $client_id);
        echo json_encode($result);
    }

    private function _check_duplicate($phone, $email, $client_id = 0) {
        $phone = trim($phone ?? '');
        $email = strtolower(trim($email ?? ''));
        $client_id = (int)$client_id;

        $db = \Config\Database::connect();
        $clients_table = $db->prefixTable('clients');
        $users_table = $db->prefixTable('users');
        $lead_status_table = $db->prefixTable('lead_status');

        $phone_match = null;
        $email_match = null;

        $clean_phone = preg_replace('/[^0-9]/', '', $phone);
        if ($clean_phone && strlen($clean_phone) >= 7) {
            $last_digits = strlen($clean_phone) >= 10 ? substr($clean_phone, -10) : substr($clean_phone, -7);
            $escaped_last = $db->escapeLikeString($last_digits);
            $escaped_raw = $db->escape($phone);

            $exclude_sql = $client_id ? " AND c.id != $client_id " : "";

            $phone_sql = "SELECT c.id, c.company_name, c.phone, COALESCE(NULLIF(c.email, ''), u.email) as email,
                                 CONCAT(o.first_name, ' ', o.last_name) AS owner_name,
                                 ls.title AS status_title
                          FROM $clients_table c 
                          LEFT JOIN $users_table u ON u.client_id = c.id AND u.deleted = 0
                          LEFT JOIN $users_table o ON o.id = c.owner_id AND o.deleted = 0
                          LEFT JOIN $lead_status_table ls ON ls.id = c.lead_status_id
                          WHERE c.deleted = 0 AND c.is_lead = 1 $exclude_sql
                            AND (c.phone LIKE '%$escaped_last%' OR u.phone LIKE '%$escaped_last%' OR c.phone = $escaped_raw OR u.phone = $escaped_raw)
                          LIMIT 1";
            $phone_match = $db->query($phone_sql)->getRow();
        }

        if ($email && strlen($email) > 3) {
            $escaped_email = $db->escape($email);
            $exclude_sql = $client_id ? " AND c.id != $client_id " : "";

            $email_sql = "SELECT c.id, c.company_name, c.phone, COALESCE(NULLIF(c.email, ''), u.email) as email,
                                 CONCAT(o.first_name, ' ', o.last_name) AS owner_name,
                                 ls.title AS status_title
                          FROM $clients_table c 
                          LEFT JOIN $users_table u ON u.client_id = c.id AND u.deleted = 0
                          LEFT JOIN $users_table o ON o.id = c.owner_id AND o.deleted = 0
                          LEFT JOIN $lead_status_table ls ON ls.id = c.lead_status_id
                          WHERE c.deleted = 0 AND c.is_lead = 1 $exclude_sql
                            AND (LOWER(TRIM(c.email)) = $escaped_email OR LOWER(TRIM(u.email)) = $escaped_email)
                          LIMIT 1";
            $email_match = $db->query($email_sql)->getRow();
        }

        $phone_exists = !empty($phone_match);
        $email_exists = !empty($email_match);

        $status = 'none';
        $message = '';

        if ($phone_exists && $email_exists) {
            $status = 'blocked';
            if ($phone_match->id == $email_match->id) {
                $info = $phone_match->company_name ? $phone_match->company_name : "Lead #$phone_match->id";
                if ($phone_match->owner_name) {
                    $info .= " | Owner: " . trim($phone_match->owner_name);
                }
                $message = "This phone number and email already exist in the database (Lead: $info). You cannot add this lead.";
            } else {
                $info_phone = $phone_match->company_name ? $phone_match->company_name : "Lead #$phone_match->id";
                $info_email = $email_match->company_name ? $email_match->company_name : "Lead #$email_match->id";
                $message = "Both phone number (Lead: $info_phone) and email (Lead: $info_email) already exist in the database. You cannot add this lead.";
            }
        } else if ($phone_exists) {
            $status = 'warning';
            $info = $phone_match->company_name ? $phone_match->company_name : "Lead #$phone_match->id";
            if ($phone_match->owner_name) {
                $info .= " | Owner: " . trim($phone_match->owner_name);
            }
            $message = "Notice: A lead with this phone number already exists ($info). You can still save.";
        } else if ($email_exists) {
            $status = 'warning';
            $info = $email_match->company_name ? $email_match->company_name : "Lead #$email_match->id";
            if ($email_match->owner_name) {
                $info .= " | Owner: " . trim($email_match->owner_name);
            }
            $message = "Notice: A lead with this email already exists ($info). You can still save.";
        }

        return array(
            "phone_exists" => $phone_exists,
            "email_exists" => $email_exists,
            "both_exist" => ($phone_exists && $email_exists),
            "status" => $status,
            "message" => $message,
            "phone_lead" => $phone_match ? array("id" => $phone_match->id, "name" => $phone_match->company_name) : null,
            "email_lead" => $email_match ? array("id" => $email_match->id, "name" => $email_match->company_name) : null
        );
    }

    /* insert or update a lead */

    function save() {
        $client_id = $this->request->getPost('id');
        $this->validate_lead_access($client_id);

        $this->validate_submitted_data(array(
            "id" => "numeric",
            "company_name" => "required"
        ));

        $labels = $this->request->getPost('labels');
        validate_list_of_numbers($labels);

        $new_status_id = $this->request->getPost('lead_status_id');
        $lead_role_permissions_model = model("App\Models\Lead_role_permissions_model");
        if ($client_id) {
            $existing_lead = $this->Clients_model->get_one($client_id);
            if ($new_status_id && (int)$existing_lead->lead_status_id !== (int)$new_status_id) {
                if (!$lead_role_permissions_model->can_transition($this->login_user, $existing_lead->lead_status_id, $new_status_id)) {
                    echo json_encode(array("success" => false, 'message' => "You are not authorized to transition this lead to the selected status."));
                    return;
                }
            }
        } else if (!$this->login_user->is_admin && $new_status_id) {
            $allowed_create_ids = $lead_role_permissions_model->get_allowed_create_status_ids($this->login_user);
            if ($allowed_create_ids !== null && !in_array((int)$new_status_id, $allowed_create_ids)) {
                echo json_encode(array("success" => false, 'message' => "You are not authorized to create a lead with this status."));
                return;
            }
        }

        $phone = $this->request->getPost('phone');
        $email = trim($this->request->getPost('email') ? $this->request->getPost('email') : "");

        // Duplicate check: if both phone and email exist in database -> block with error
        $dup_check = $this->_check_duplicate($phone, $email, $client_id);
        if ($dup_check['both_exist']) {
            echo json_encode(array("success" => false, 'message' => $dup_check['message']));
            return;
        }

        $data = array(
            "company_name" => $this->request->getPost('company_name'),
            "type" => $this->request->getPost('account_type') ? $this->request->getPost('account_type') : "person",
            "phone" => $phone,
            "email" => $email,
            "is_lead" => 1,
            "preferred_country" => $this->request->getPost('preferred_country'),
            "ielts_status" => $this->request->getPost('ielts_status'),
            "ielts_score" => $this->request->getPost('ielts_score'),
            "qualification" => $this->request->getPost('qualification'),
            "batch_name" => $this->request->getPost('batch_name'),
            "preferred_intake" => $this->request->getPost('preferred_intake')
        );

        if ($new_status_id) {
            $data["lead_status_id"] = $new_status_id;
        }

        if ($this->request->getPost('owner_id') !== null) {
            $data["owner_id"] = $this->request->getPost('owner_id') ? $this->request->getPost('owner_id') : 0;
        } else if (!$client_id) {
            $data["owner_id"] = $this->login_user->id;
        }

        if ($this->request->getPost('lead_source_id')) {
            $data["lead_source_id"] = $this->request->getPost('lead_source_id');
        }

        if (!$client_id) {
            $data["created_date"] = get_current_utc_time();
            $data["data_logger_id"] = $this->login_user->id;
            if (!$new_status_id) {
                $cold_lead = $this->Lead_status_model->get_one_where(array("title" => "Cold Lead", "deleted" => 0));
                $data["lead_status_id"] = ($cold_lead && $cold_lead->id) ? $cold_lead->id : $this->Lead_status_model->get_first_status();
            }
        }

        $data = clean_data($data);

        $save_id = $this->Clients_model->ci_save($data, $client_id);
        if ($save_id) {
            if ($client_id && $new_status_id && isset($existing_lead) && (int)$existing_lead->lead_status_id !== (int)$new_status_id) {
                $this->_log_lead_status_change($save_id, $existing_lead->lead_status_id, $new_status_id);
            }
            // sync primary contact in users table
            $name = $data["company_name"];
            $name_parts = explode(" ", $name, 2);
            $first_name = $name_parts[0];
            $last_name = isset($name_parts[1]) ? $name_parts[1] : '';

            $primary_contact_id = $this->Clients_model->get_primary_contact($save_id);
            if ($primary_contact_id) {
                $contact_data = array(
                    "first_name" => $first_name,
                    "last_name" => $last_name,
                    "phone" => $data["phone"]
                );
                if ($email) {
                    $contact_data["email"] = $email;
                }
                $this->Users_model->ci_save($contact_data, $primary_contact_id);
            } else if ($email || $data["phone"]) {
                $contact_data = array(
                    "first_name" => $first_name,
                    "last_name" => $last_name,
                    "client_id" => $save_id,
                    "user_type" => "lead",
                    "email" => $email ? $email : "",
                    "phone" => $data["phone"] ? $data["phone"] : "",
                    "created_at" => get_current_utc_time(),
                    "is_primary_contact" => 1
                );
                $this->Users_model->ci_save($contact_data);
            }

            save_custom_fields("leads", $save_id, $this->login_user->is_admin, $this->login_user->user_type);

            if (!$client_id) {
                log_notification("lead_created", array("lead_id" => $save_id), $this->login_user->id);
            }

            $success_message = app_lang('record_saved');
            $warning_message = '';
            if ($dup_check['status'] === 'warning') {
                $warning_message = $dup_check['message'];
                $success_message .= " (" . $dup_check['message'] . ")";
            }

            echo json_encode(array(
                "success" => true,
                "data" => $this->_row_data($save_id),
                'id' => $save_id,
                'view' => $this->request->getPost('view'),
                'message' => $success_message,
                'warning_message' => $warning_message
            ));
        } else {
            echo json_encode(array("success" => false, 'message' => app_lang('error_occurred')));
        }
    }

    /* delete or undo a lead */

    function delete() {
        $this->validate_submitted_data(array(
            "id" => "required|numeric"
        ));

        $id = $this->request->getPost('id');
        $this->validate_lead_access($id);

        if ($this->Clients_model->delete_client_and_sub_items($id)) {
            echo json_encode(array("success" => true, 'message' => app_lang('record_deleted')));
        } else {
            echo json_encode(array("success" => false, 'message' => app_lang('record_cannot_be_deleted')));
        }
    }

    /* list of leads, prepared for datatable  */

    function list_data($is_mobile = 0) {
        validate_numeric_value($is_mobile);

        $this->access_only_allowed_members();
        $custom_fields = $this->Custom_fields_model->get_available_fields_for_table("leads", $this->login_user->is_admin, $this->login_user->user_type);

        $show_own_leads_only_user_id = $this->show_own_leads_only_user_id();

        $lead_role_permissions_model = model("App\Models\Lead_role_permissions_model");
        $allowed_status_ids = $lead_role_permissions_model->get_allowed_view_status_ids($this->login_user);

        $options = array(
            "custom_fields" => $custom_fields,
            "leads_only" => true,
            "status" => $this->request->getPost('status'),
            "preferred_country" => $this->request->getPost('preferred_country'),
            "source" => $this->request->getPost('source'),
            "owner_id" => $show_own_leads_only_user_id ? $show_own_leads_only_user_id : $this->request->getPost('owner_id'),
            "start_date" => $this->request->getPost("start_date"),
            "end_date" => $this->request->getPost("end_date"),
            "label_id" => $this->request->getPost('label_id'),
            "allowed_status_ids" => $allowed_status_ids,
            "custom_field_filter" => $this->prepare_custom_field_filter_values("leads", $this->login_user->is_admin, $this->login_user->user_type)
        );

        $all_options = append_server_side_filtering_commmon_params($options);

        $result = $this->Clients_model->get_details($all_options);

        //by this, we can handel the server side or client side from the app table prams.
        if (get_array_value($all_options, "server_side")) {
            $list_data = get_array_value($result, "data");
        } else {
            $list_data = $result->getResult();
            $result = array();
        }

        $result_data = array();
        foreach ($list_data as $data) {
            $result_data[] = $this->_make_row($data, $custom_fields, $is_mobile);
        }

        $result["data"] = $result_data;

        echo json_encode($result);
    }

    /* return a row of lead list table */

    private function _row_data($id) {
        $custom_fields = $this->Custom_fields_model->get_available_fields_for_table("leads", $this->login_user->is_admin, $this->login_user->user_type);
        $options = array(
            "id" => $id,
            "custom_fields" => $custom_fields,
            "leads_only" => true
        );
        $data = $this->Clients_model->get_details($options)->getRow();
        return $this->_make_row($data, $custom_fields);
    }

    /* prepare a row of lead list table */

    private function _make_row($data, $custom_fields, $is_mobile = 0) {
        //primary contact 
        $image_url = get_avatar($data->contact_avatar);
        $contact = "<div class='d-inline-flex align-items-center text-nowrap'><span class='avatar avatar-xs mr10 flex-shrink-0'><img src='$image_url' alt='...'></span><span>$data->primary_contact</span></div>";
        $primary_contact = get_lead_contact_profile_link($data->primary_contact_id, $contact);

        //lead owner
        $owner = "-";
        if ($data->owner_id) {
            $owner_image_url = get_avatar($data->owner_avatar);
            $owner_user = "<div class='d-inline-flex align-items-center text-nowrap'><span class='avatar avatar-xs mr10 flex-shrink-0'><img src='$owner_image_url' alt='...'></span><span>$data->owner_name</span></div>";
            $owner = get_team_member_profile_link($data->owner_id, $owner_user);
        }

        $phone = $data->phone ? $data->phone : "";
        if ($data->primary_contact_phone && $data->primary_contact_phone != $data->phone) {
            $phone .= ($phone ? ", " : "") . $data->primary_contact_phone;
        }
        $phone = $phone ?: "-";

        $email = $data->email ? "<a href='mailto:$data->email' class='text-default'>$data->email</a>" : "-";

        if ($is_mobile) {
            $title_content = "<div class='p-1'><span>" . $data->company_name . "</span>
            <div class='badge float-end' style='background-color: $data->lead_status_color; margin: 0 !important;'>" . $data->lead_status_title . "</div>
            </div>";

            $name = "
                    <div class='box-wrapper'>" .
                anchor(get_uri("leads/view/" . $data->id), $title_content, array("class" => "box-label"))
                . "</div>";
        } else {
            $name = anchor(get_uri("leads/view/" . $data->id), $data->company_name, array("class" => "js-selection-id", "data-id" => $data->id));
        }

        $country = $data->preferred_country ? "<span class='badge bg-light text-dark border'>" . htmlspecialchars($data->preferred_country) . "</span>" : "-";

        $row_data = array(
            $name,
            $data->primary_contact ? $primary_contact : "",
            $phone,
            $email,
            $country,
            $owner,
            $data->created_date,
            format_to_datetime($data->created_date)
        );

        $row_data[] = js_anchor($data->lead_status_title, array("style" => "background-color: $data->lead_status_color", "class" => "badge", "data-id" => $data->id, "data-value" => $data->lead_status_id, "data-act" => "update-lead-status"));

        foreach ($custom_fields as $field) {
            $cf_id = "cfv_" . $field->id;
            $row_data[] = $this->template->view("custom_fields/output_" . $field->field_type, array("value" => $data->$cf_id));
        }

        $row_data[] = modal_anchor(get_uri("leads/modal_form"), "<i data-feather='edit' class='icon-16'></i>", array("class" => "edit", "title" => app_lang('edit_lead'), "data-post-id" => $data->id))
            . js_anchor("<i data-feather='x' class='icon-16'></i>", array('title' => app_lang('delete_lead'), "class" => "delete", "data-id" => $data->id, "data-action-url" => get_uri("leads/delete"), "data-action" => "delete-confirmation"));

        return $row_data;
    }

    /* load lead details view */

    function view($client_id = 0, $tab = "") {
        $this->check_module_availability("module_lead");
        validate_numeric_value($client_id);

        if ($client_id) {
            $options = array("id" => $client_id);
            $lead_info = $this->Clients_model->get_details($options)->getRow();
            $this->validate_lead_access($client_id);

            if ($lead_info && $lead_info->is_lead) {
                $view_data = $this->make_access_permissions_view_data();

                $view_data['lead_info'] = $lead_info;

                $view_data["tab"] = clean_data($tab);

                return $this->template->rander("leads/view", $view_data);
            } else {
                show_404();
            }
        } else {
            show_404();
        }
    }

    /* load estimates tab  */

    function estimates($client_id) {
        if ($client_id) {
            validate_numeric_value($client_id);
            $this->validate_lead_access($client_id);
            $view_data["lead_info"] = $this->Clients_model->get_one($client_id);
            $view_data['client_id'] = $client_id;

            $view_data["custom_field_headers"] = $this->Custom_fields_model->get_custom_field_headers_for_table("estimates", $this->login_user->is_admin, $this->login_user->user_type);
            $view_data["custom_field_filters"] = $this->Custom_fields_model->get_custom_field_filters("estimates", $this->login_user->is_admin, $this->login_user->user_type);

            $access_info = $this->get_access_info("estimate");
            $view_data["show_estimate_request_info"] = (get_setting("module_estimate_request") && $access_info->access_type == "all") ? true : false;

            return $this->template->view("leads/estimates/estimates", $view_data);
        }
    }

    /* load estimate requests tab  */

    function estimate_requests($client_id) {
        if ($client_id) {
            validate_numeric_value($client_id);
            $this->validate_lead_access($client_id);
            $view_data['client_id'] = $client_id;
            return $this->template->view("leads/estimates/estimate_requests", $view_data);
        }
    }

    /* load files tab */

    function files($client_id) {
        validate_numeric_value($client_id);
        $this->validate_lead_access($client_id);

        $options = array("client_id" => $client_id);
        $view_data['files'] = $this->General_files_model->get_details($options)->getResult();
        $view_data['client_id'] = $client_id;
        return $this->template->view("leads/files/index", $view_data);
    }

    /* file upload modal */

    function file_modal_form() {
        $id = $this->request->getPost('id');
        validate_numeric_value($id);

        $view_data['model_info'] = $this->General_files_model->get_one($id);
        $client_id = $this->request->getPost('client_id') ? $this->request->getPost('client_id') : $view_data['model_info']->client_id;

        $this->validate_lead_access($client_id);

        $view_data['client_id'] = $client_id;
        return $this->template->view('leads/files/modal_form', $view_data);
    }

    /* save file data and move temp file to parmanent file directory */

    function save_file() {


        $this->validate_submitted_data(array(
            "id" => "numeric",
            "client_id" => "required|numeric"
        ));

        $client_id = $this->request->getPost('client_id');
        $this->validate_lead_access($client_id);

        $files = $this->request->getPost("files");
        $success = false;
        $now = get_current_utc_time();

        $target_path = getcwd() . "/" . get_general_file_path("client", $client_id);

        //process the fiiles which has been uploaded by dropzone
        if ($files && get_array_value($files, 0)) {
            foreach ($files as $file) {
                $file_name = $this->request->getPost('file_name_' . $file);
                $file_info = move_temp_file($file_name, $target_path);
                if ($file_info) {
                    $data = array(
                        "client_id" => $client_id,
                        "file_name" => get_array_value($file_info, 'file_name'),
                        "file_id" => get_array_value($file_info, 'file_id'),
                        "service_type" => get_array_value($file_info, 'service_type'),
                        "description" => $this->request->getPost('description_' . $file),
                        "file_size" => $this->request->getPost('file_size_' . $file),
                        "created_at" => $now,
                        "uploaded_by" => $this->login_user->id,
                        "context" => "client",
                        "context_id" => $client_id
                    );
                    $success = $this->General_files_model->ci_save($data);
                } else {
                    $success = false;
                }
            }
        }


        if ($success) {
            echo json_encode(array("success" => true, 'message' => app_lang('record_saved')));
        } else {
            echo json_encode(array("success" => false, 'message' => app_lang('error_occurred')));
        }
    }

    /* list of files, prepared for datatable  */

    function files_list_data($client_id = 0) {
        validate_numeric_value($client_id);
        $this->validate_lead_access($client_id);

        $options = array("client_id" => $client_id);
        $list_data = $this->General_files_model->get_details($options)->getResult();
        $result = array();
        foreach ($list_data as $data) {
            $result[] = $this->_make_file_row($data);
        }
        echo json_encode(array("data" => $result));
    }

    private function _make_file_row($data) {
        $file_icon = get_file_icon(strtolower(pathinfo($data->file_name, PATHINFO_EXTENSION)));

        $image_url = get_avatar($data->uploaded_by_user_image);
        $uploaded_by = "<span class='avatar avatar-xs mr10'><img src='$image_url' alt='...'></span> $data->uploaded_by_user_name";

        $uploaded_by = get_team_member_profile_link($data->uploaded_by, $uploaded_by);

        $description = "<div class='float-start'>" .
            js_anchor(remove_file_prefix($data->file_name), array('title' => "", "data-toggle" => "app-modal", "data-sidebar" => "0", "data-url" => get_uri("leads/view_file/" . $data->id), "class" => "text-break-space"));

        if ($data->description) {
            $description .= "<div>" . $data->description . "</div></div>";
        } else {
            $description .= "</div>";
        }

        $options = anchor(get_uri("leads/download_file/" . $data->id), "<i data-feather='download-cloud' class='icon-16'></i>", array("title" => app_lang("download")));

        $options .= js_anchor("<i data-feather='x' class='icon-16'></i>", array('title' => app_lang('delete_file'), "class" => "delete", "data-id" => $data->id, "data-action-url" => get_uri("leads/delete_file"), "data-action" => "delete-confirmation"));

        return array(
            $data->id,
            "<div data-feather='$file_icon' class='mr10 float-start'></div>" . $description,
            convert_file_size($data->file_size),
            $uploaded_by,
            format_to_datetime($data->created_at),
            $options
        );
    }

    function view_file($file_id = 0) {
        validate_numeric_value($file_id);
        $file_info = $this->General_files_model->get_details(array("id" => $file_id))->getRow();

        if ($file_info) {
            if (!$file_info->client_id) {
                app_redirect("forbidden");
            }

            $this->validate_lead_access($file_info->client_id);

            $view_data['can_comment_on_files'] = false;

            $file_url = get_source_url_of_file(make_array_of_file($file_info), get_general_file_path("client", $file_info->client_id));

            $view_data["file_url"] = $file_url;
            $view_data["is_image_file"] = is_image_file($file_info->file_name);
            $view_data["is_iframe_preview_available"] = is_iframe_preview_available($file_info->file_name);
            $view_data["is_google_preview_available"] = is_google_preview_available($file_info->file_name);
            $view_data["is_viewable_video_file"] = is_viewable_video_file($file_info->file_name);
            $view_data["is_google_drive_file"] = ($file_info->file_id && $file_info->service_type == "google") ? true : false;
            $view_data["is_iframe_preview_available"] = is_iframe_preview_available($file_info->file_name);

            $view_data["file_info"] = $file_info;
            $view_data['file_id'] = $file_id;
            return $this->template->view("leads/files/view", $view_data);
        } else {
            show_404();
        }
    }

    /* download a file */

    function download_file($id) {
        validate_numeric_value($id);

        $file_info = $this->General_files_model->get_one($id);

        if (!$file_info->client_id) {
            app_redirect("forbidden");
        }

        $this->validate_lead_access($file_info->client_id);

        //serilize the path
        $file_data = serialize(array(make_array_of_file($file_info)));

        return $this->download_app_files(get_general_file_path("client", $file_info->client_id), $file_data);
    }

    /* delete a file */

    function delete_file() {

        $id = $this->request->getPost('id');
        validate_numeric_value($id);

        $info = $this->General_files_model->get_one($id);

        if (!$info->client_id) {
            app_redirect("forbidden");
        }

        $this->validate_lead_access($info->client_id);

        if ($this->General_files_model->delete($id)) {

            //delete the files
            delete_app_files(get_general_file_path("client", $info->client_id), array(make_array_of_file($info)));

            echo json_encode(array("success" => true, 'message' => app_lang('record_deleted')));
        } else {
            echo json_encode(array("success" => false, 'message' => app_lang('record_cannot_be_deleted')));
        }
    }

    function contact_profile($contact_id = 0, $tab = "") {
        validate_numeric_value($contact_id);
        $this->check_module_availability("module_lead");

        $view_data['user_info'] = $this->Users_model->get_one($contact_id);
        $this->validate_lead_access($view_data['user_info']->client_id);

        $view_data['lead_info'] = $this->Clients_model->get_one($view_data['user_info']->client_id);
        $view_data['tab'] = clean_data($tab);
        if ($view_data['user_info']->user_type === "lead") {

            $view_data['show_cotact_info'] = true;
            $view_data['show_social_links'] = true;
            $view_data['social_link'] = $this->Social_links_model->get_one($contact_id);
            return $this->template->rander("leads/contacts/view", $view_data);
        } else {
            show_404();
        }
    }

    /* load contacts tab  */

    function contacts($client_id) {
        if ($client_id) {
            validate_numeric_value($client_id);
            $this->validate_lead_access($client_id);
            $view_data['client_id'] = $client_id;
            $view_data["custom_field_headers"] = $this->Custom_fields_model->get_custom_field_headers_for_table("lead_contacts", $this->login_user->is_admin, $this->login_user->user_type);
            $view_data["custom_field_filters"] = $this->Custom_fields_model->get_custom_field_filters("lead_contacts", $this->login_user->is_admin, $this->login_user->user_type);

            return $this->template->view("leads/contacts/index", $view_data);
        }
    }

    /* contact add modal */

    function add_new_contact_modal_form() {
        $view_data['model_info'] = $this->Users_model->get_one(0);
        $view_data['model_info']->client_id = $this->request->getPost('client_id');
        $this->validate_lead_access($view_data['model_info']->client_id);

        $view_data["custom_fields"] = $this->Custom_fields_model->get_combined_details("lead_contacts", $view_data['model_info']->id, $this->login_user->is_admin, $this->login_user->user_type)->getResult();
        return $this->template->view('leads/contacts/modal_form', $view_data);
    }

    /* load contact's general info tab view */

    function contact_general_info_tab($contact_id = 0) {
        if ($contact_id) {
            validate_numeric_value($contact_id);

            $view_data['model_info'] = $this->Users_model->get_one($contact_id);
            $this->validate_lead_access($view_data['model_info']->client_id);
            $view_data["custom_fields"] = $this->Custom_fields_model->get_combined_details("lead_contacts", $contact_id, $this->login_user->is_admin, $this->login_user->user_type)->getResult();

            $view_data['label_column'] = "col-md-2";
            $view_data['field_column'] = "col-md-10";
            return $this->template->view('leads/contacts/contact_general_info_tab', $view_data);
        }
    }

    /* load contact's company info tab view */

    function company_info_tab($client_id = 0) {
        if ($client_id) {
            validate_numeric_value($client_id);
            $this->validate_lead_access($client_id);

            $view_data['model_info'] = $this->Clients_model->get_one($client_id);
            $all_statuses = $this->Lead_status_model->get_details()->getResult();
            $lead_role_permissions_model = model("App\Models\Lead_role_permissions_model");
            if ($view_data['model_info']->lead_status_id && !$this->login_user->is_admin) {
                $current_status_id = (int)$view_data['model_info']->lead_status_id;
                $filtered_statuses = array();
                foreach ($all_statuses as $st) {
                    if ((int)$st->id === $current_status_id || $lead_role_permissions_model->can_transition($this->login_user, $current_status_id, (int)$st->id)) {
                        $filtered_statuses[] = $st;
                    }
                }
                $view_data['statuses'] = $filtered_statuses;
            } else {
                $view_data['statuses'] = $all_statuses;
            }
            $view_data['sources'] = $this->Lead_source_model->get_details()->getResult();

            $view_data["custom_fields"] = $this->Custom_fields_model->get_combined_details("leads", $client_id, $this->login_user->is_admin, $this->login_user->user_type)->getResult();

            $view_data['label_column'] = "col-md-2";
            $view_data['field_column'] = "col-md-10";

            $view_data["owners_dropdown"] = $this->_get_owners_dropdown();
            $view_data['label_suggestions'] = $this->make_labels_dropdown("client", $view_data['model_info']->labels);

            return $this->template->view('leads/contacts/company_info_tab', $view_data);
        }
    }

    /* load contact's social links tab view */

    function contact_social_links_tab($contact_id = 0) {
        if ($contact_id) {
            validate_numeric_value($contact_id);
            $this->access_only_allowed_members();

            $view_data['user_id'] = $contact_id;
            $view_data['user_type'] = "lead";
            $view_data['model_info'] = $this->Social_links_model->get_one($contact_id);
            return $this->template->view('users/social_links', $view_data);
        }
    }

    /* insert/upadate a contact */

    function save_contact() {
        $contact_id = $this->request->getPost('contact_id');
        $client_id = $this->request->getPost('client_id');

        $this->validate_lead_access($client_id);

        $user_data = array(
            "first_name" => $this->request->getPost('first_name'),
            "last_name" => $this->request->getPost('last_name'),
            "phone" => $this->request->getPost('phone'),
            "skype" => $this->request->getPost('skype'),
            "job_title" => $this->request->getPost('job_title'),
            "gender" => $this->request->getPost('gender'),
            "note" => $this->request->getPost('note'),
            "user_type" => "lead"
        );

        $this->validate_submitted_data(array(
            "first_name" => "required",
            "last_name" => "required",
            "client_id" => "required|numeric",
            "email" => "valid_email|max_length[100]"
        ));

        $email = $this->request->getPost('email');
        if (!$email) {
            $email = "";
        }

        if ($contact_id) {
            //update
            validate_numeric_value($contact_id);
            $contact_info = $this->Users_model->get_one($contact_id);
            if ($email && $contact_info && $contact_info->email != $email) {
                if ($this->Users_model->is_email_exists($email)) {
                    echo json_encode(array("success" => false, 'message' => app_lang('duplicate_email')));
                    exit();
                }
                $user_data["email"] = strtolower(trim($email));
            }
        } else {
            if ($email && $this->Users_model->is_email_exists($email)) {
                echo json_encode(array("success" => false, 'message' => app_lang('duplicate_email')));
                exit();
            }
            $user_data["email"] = strtolower(trim($email));

            //inserting new contact. client_id is required
            //we'll save following fields only when creating a new contact from this form
            $user_data["client_id"] = $client_id;
            $user_data["created_at"] = get_current_utc_time();
        }

        //by default, the first contact of a lead is the primary contact
        //check existing primary contact. if not found then set the first contact = primary contact
        $primary_contact = $this->Clients_model->get_primary_contact($client_id);
        if (!$primary_contact) {
            $user_data['is_primary_contact'] = 1;
        }

        //only admin can change existing primary contact
        $is_primary_contact = $this->request->getPost('is_primary_contact');
        if ($is_primary_contact && $this->login_user->is_admin) {
            $user_data['is_primary_contact'] = 1;
        }

        $user_data = clean_data($user_data);

        $save_id = $this->Users_model->ci_save($user_data, $contact_id);
        if ($save_id) {

            save_custom_fields("lead_contacts", $save_id, $this->login_user->is_admin, $this->login_user->user_type);

            //has changed the existing primary contact? updete previous primary contact and set is_primary_contact=0
            if ($is_primary_contact) {
                $user_data = array("is_primary_contact" => 0);
                $this->Users_model->ci_save($user_data, $primary_contact);
            }

            echo json_encode(array("success" => true, "data" => $this->_contact_row_data($save_id), 'id' => $contact_id, 'message' => app_lang('record_saved')));
        } else {
            echo json_encode(array("success" => false, 'message' => app_lang('error_occurred')));
        }
    }

    //save social links of a contact
    function save_contact_social_links($contact_id = 0) {
        validate_numeric_value($contact_id);

        $lead_info = $this->Users_model->get_one($contact_id);
        $this->validate_lead_access($lead_info->client_id);

        $id = 0;

        //find out, the user has existing social link row or not? if found update the row otherwise add new row.
        $has_social_links = $this->Social_links_model->get_one($contact_id);
        if (isset($has_social_links->id)) {
            $id = $has_social_links->id;
        }

        $social_link_data = array(
            "facebook" => $this->request->getPost('facebook'),
            "twitter" => $this->request->getPost('twitter'),
            "linkedin" => $this->request->getPost('linkedin'),
            "digg" => $this->request->getPost('digg'),
            "youtube" => $this->request->getPost('youtube'),
            "pinterest" => $this->request->getPost('pinterest'),
            "instagram" => $this->request->getPost('instagram'),
            "github" => $this->request->getPost('github'),
            "tumblr" => $this->request->getPost('tumblr'),
            "vine" => $this->request->getPost('vine'),
            "whatsapp" => $this->request->getPost('whatsapp'),
            "user_id" => $contact_id,
            "id" => $id ? $id : $contact_id
        );

        $social_link_data = clean_data($social_link_data);

        $this->Social_links_model->ci_save($social_link_data, $id);
        echo json_encode(array("success" => true, 'message' => app_lang('record_updated')));
    }

    //save profile image of a contact
    function save_profile_image($user_id = 0) {
        validate_numeric_value($user_id);
        $lead_info = $this->Users_model->get_one($user_id);
        $this->validate_lead_access($lead_info->client_id);

        //process the the file which has uploaded by dropzone
        $profile_image = str_replace("~", ":", $this->request->getPost("profile_image"));

        if ($profile_image) {
            $profile_image = serialize(move_temp_file("avatar.png", get_setting("profile_image_path"), "", $profile_image));

            //delete old file
            delete_app_files(get_setting("profile_image_path"), array(@unserialize($lead_info->image)));

            $image_data = array("image" => $profile_image);
            $this->Users_model->ci_save($image_data, $user_id);
            echo json_encode(array("success" => true, 'message' => app_lang('profile_image_changed')));
        }

        //process the the file which has uploaded using manual file submit
        if ($_FILES) {
            $profile_image_file = get_array_value($_FILES, "profile_image_file");
            $image_file_name = get_array_value($profile_image_file, "tmp_name");
            $image_file_size = get_array_value($profile_image_file, "size");
            if ($image_file_name) {
                if (!$this->check_profile_image_dimension($image_file_name)) {
                    echo json_encode(array("success" => false, 'message' => app_lang('profile_image_error_message')));
                    exit();
                }

                $profile_image = serialize(move_temp_file("avatar.png", get_setting("profile_image_path"), "", $image_file_name, "", "", false, $image_file_size));

                //delete old file
                if ($lead_info->image) {
                    delete_app_files(get_setting("profile_image_path"), array(@unserialize($lead_info->image)));
                }


                $image_data = array("image" => $profile_image);
                $this->Users_model->ci_save($image_data, $user_id);
                echo json_encode(array("success" => true, 'message' => app_lang('profile_image_changed'), "reload_page" => true));
            }
        }
    }

    /* delete or undo a contact */

    function delete_contact() {

        $this->validate_submitted_data(array(
            "id" => "required|numeric"
        ));

        $id = $this->request->getPost('id');

        $lead_info = $this->Users_model->get_one($id);
        $this->validate_lead_access($lead_info->client_id);

        if ($this->request->getPost('undo')) {
            if ($this->Users_model->delete($id, true)) {
                echo json_encode(array("success" => true, "data" => $this->_contact_row_data($id), "message" => app_lang('record_undone')));
            } else {
                echo json_encode(array("success" => false, app_lang('error_occurred')));
            }
        } else {
            if ($this->Users_model->delete($id)) {
                echo json_encode(array("success" => true, 'message' => app_lang('record_deleted')));
            } else {
                echo json_encode(array("success" => false, 'message' => app_lang('record_cannot_be_deleted')));
            }
        }
    }

    /* list of contacts, prepared for datatable  */

    function contacts_list_data($client_id = 0, $is_mobile = 0) {
        validate_numeric_value($client_id);
        $this->validate_lead_access($client_id);

        $custom_fields = $this->Custom_fields_model->get_available_fields_for_table("lead_contacts", $this->login_user->is_admin, $this->login_user->user_type);

        $options = array("user_type" => "lead", "client_id" => $client_id, "custom_fields" => $custom_fields, "custom_field_filter" => $this->prepare_custom_field_filter_values("lead_contacts", $this->login_user->is_admin, $this->login_user->user_type));
        $list_data = $this->Users_model->get_details($options)->getResult();
        $result = array();
        foreach ($list_data as $data) {
            $result[] = $this->_make_contact_row($data, $custom_fields, $is_mobile);
        }
        echo json_encode(array("data" => $result));
    }

    /* return a row of contact list table */

    private function _contact_row_data($id) {
        $custom_fields = $this->Custom_fields_model->get_available_fields_for_table("lead_contacts", $this->login_user->is_admin, $this->login_user->user_type);
        $options = array(
            "id" => $id,
            "user_type" => "lead",
            "custom_fields" => $custom_fields
        );
        $data = $this->Users_model->get_details($options)->getRow();
        return $this->_make_contact_row($data, $custom_fields);
    }

    /* prepare a row of contact list table */

    private function _make_contact_row($data, $custom_fields, $is_mobile = 0) {
        $full_name = $data->first_name . " " . $data->last_name . " ";
        $primary_contact = "";
        $primary_contact_class = "";
        if ($data->is_primary_contact == "1") {
            if ($is_mobile) {
                $primary_contact_class = "primary-contact";
            } else {
                $primary_contact = "<span class='bg-info badge text-white'>" . app_lang('primary_contact') . "</span>";
            }
        }

        $image_url = get_avatar($data->image);
        $user_avatar = "<span class='avatar avatar-xs $primary_contact_class'><img src='$image_url' alt='...'></span>";

        $contact_link = anchor(get_uri("leads/contact_profile/" . $data->id), $full_name . $primary_contact);
        if ($this->login_user->user_type === "lead") {
            $contact_link = $full_name; //don't show clickable link to lead
        }

        $phone = '';
        if ($data->phone) {
            $phone = "
                <div class='mt5'>
                    <span class='text-off'>
                        <i data-feather='phone' class='icon-14 mr5 mt0'></i>
                    </span>
                    " . $data->phone . "
                </div>";
        }

        $email_and_phone = "";

        if ($is_mobile) {
            $user_avatar = "
                <div class='box-wrapper'>
                    <div class='box-avatar hover mr0'>" . $user_avatar . "</div>
                </div>";

            $contact_link =  "
                <div class='box-wrapper'>
                    <div class='box'>
                        <div class='box-content align-content-center'>
                            " . $contact_link . "
                            <div class='text-off'>" . $data->job_title . "</div>
                        </div>
                    </div>
                </div>";

            $email_and_phone = "<div class='box-wrapper'>
                <div class='box'>
                    <div class='box-content'>
                        <div>
                            <span class='text-off'>
                                <i data-feather='mail' class='icon-14 mr5 mt0'></i>
                            </span>
                            <span class='text-wrap'>" . $data->email . "</span>
                        </div>
                            " . $phone . "
                    </div>
                </div>
            </div>";
        }


        $row_data = array(
            $user_avatar,
            $contact_link,
            $email_and_phone,
            $data->job_title,
            $data->email,
            $data->phone ? $data->phone : "-",
            $data->skype ? $data->skype : "-"
        );

        foreach ($custom_fields as $field) {
            $cf_id = "cfv_" . $field->id;
            $row_data[] = $this->template->view("custom_fields/output_" . $field->field_type, array("value" => $data->$cf_id));
        }

        $row_data[] = js_anchor("<i data-feather='x' class='icon-16'></i>", array('title' => app_lang('delete_contact'), "class" => "delete", "data-id" => "$data->id", "data-action-url" => get_uri("leads/delete_contact"), "data-action" => "delete"));

        return $row_data;
    }

    /* upadate a lead status */

    function save_lead_status($id = 0) {
        validate_numeric_value($id);
        $this->validate_lead_access($id);

        $new_status_id = (int)$this->request->getPost('value');
        $lead_info = $this->Clients_model->get_one($id);
        $current_status_id = (int)$lead_info->lead_status_id;

        $lead_role_permissions_model = model("App\Models\Lead_role_permissions_model");
        if (!$lead_role_permissions_model->can_transition($this->login_user, $current_status_id, $new_status_id)) {
            echo json_encode(array("success" => false, "message" => "You are not authorized to transition this lead to the selected status."));
            return;
        }

        $data = array(
            "lead_status_id" => $new_status_id
        );

        $save_id = $this->Clients_model->ci_save($data, $id);

        if ($save_id) {
            $this->_log_lead_status_change($save_id, $current_status_id, $new_status_id);
            echo json_encode(array("success" => true, "data" => $this->_row_data($save_id), 'id' => $save_id, "message" => app_lang('record_saved')));
        } else {
            echo json_encode(array("success" => false, "message" => app_lang('error_occurred')));
        }
    }

    function all_leads_kanban() {
        $this->access_only_allowed_members();
        $this->check_module_availability("module_lead");

        $view_data['owners_dropdown'] = $this->_get_owners_dropdown("filter");
        $view_data['lead_sources'] = $this->Lead_source_model->get_details()->getResult();
        $view_data['labels_dropdown'] = json_encode($this->make_labels_dropdown("client", "", true));
        $lead_countries_model = model("App\Models\Lead_countries_model");
        $view_data['countries_filter_dropdown'] = $lead_countries_model->get_country_filter_dropdown();
        $view_data["custom_field_filters"] = $this->Custom_fields_model->get_custom_field_filters("leads", $this->login_user->is_admin, $this->login_user->user_type);

        return $this->template->rander("leads/kanban/all_leads", $view_data);
    }

    function all_leads_kanban_data() {
        $this->access_only_allowed_members();
        $this->check_module_availability("module_lead");
        $show_own_leads_only_user_id = $this->show_own_leads_only_user_id();

        $lead_role_permissions_model = model("App\Models\Lead_role_permissions_model");
        $allowed_status_ids = $lead_role_permissions_model->get_allowed_view_status_ids($this->login_user);

        $options = array(
            "status" => $this->request->getPost('status'),
            "preferred_country" => $this->request->getPost('preferred_country'),
            "owner_id" => $show_own_leads_only_user_id ? $show_own_leads_only_user_id : $this->request->getPost('owner_id'),
            "source" => $this->request->getPost('source'),
            "search" => $this->request->getPost('search'),
            "label_id" => $this->request->getPost('label_id'),
            "allowed_status_ids" => $allowed_status_ids,
            "custom_field_filter" => $this->prepare_custom_field_filter_values("leads", $this->login_user->is_admin, $this->login_user->user_type)
        );

        $view_data["leads"] = $this->Clients_model->get_leads_kanban_details($options)->getResult();

        $all_statuses = $this->Lead_status_model->get_details()->getResult();
        $filtered_columns = array();
        foreach ($all_statuses as $col) {
            if ($allowed_status_ids === null || in_array((int)$col->id, $allowed_status_ids)) {
                $filtered_columns[] = $col;
            }
        }

        $view_data["total_columns"] = count($filtered_columns);
        $view_data["columns"] = $filtered_columns;

        $status_transition_map = array();
        $is_admin = $this->login_user->is_admin ? true : false;
        foreach ($filtered_columns as $col) {
            $from_id = (int)$col->id;
            if ($is_admin) {
                $status_transition_map[$from_id] = null;
            } else {
                $allowed_move_ids = $lead_role_permissions_model->get_allowed_move_status_ids($this->login_user, $from_id);
                $status_transition_map[$from_id] = $allowed_move_ids;
            }
        }
        $view_data["status_transition_map"] = $status_transition_map;
        $view_data["is_admin"] = $is_admin;

        return $this->template->view('leads/kanban/kanban_view', $view_data);
    }

    function save_lead_sort_and_status() {
        $this->check_module_availability("module_lead");

        $this->validate_submitted_data(array(
            "id" => "required|numeric"
        ));

        $id = $this->request->getPost('id');
        $this->validate_lead_access($id);

        $lead_status_id = $this->request->getPost('lead_status_id');
        $data = array(
            "sort" => $this->request->getPost('sort')
        );

        if ($lead_status_id) {
            $lead_info = $this->Clients_model->get_one($id);
            $current_status_id = (int)$lead_info->lead_status_id;
            $new_status_id = (int)$lead_status_id;

            $lead_role_permissions_model = model("App\Models\Lead_role_permissions_model");
            if (!$lead_role_permissions_model->can_transition($this->login_user, $current_status_id, $new_status_id)) {
                echo json_encode(array("success" => false, "message" => "You are not authorized to transition this lead to the selected status."));
                return;
            }

            $data["lead_status_id"] = $lead_status_id;
        }

        $this->Clients_model->ci_save($data, $id);
        if ($lead_status_id && isset($current_status_id) && isset($new_status_id)) {
            $this->_log_lead_status_change($id, $current_status_id, $new_status_id);
        }
        echo json_encode(array("success" => true, "message" => app_lang('record_saved')));
    }

    /* load lead transfer modal form */
    function transfer_modal_form() {
        $lead_id = $this->request->getPost('lead_id');
        validate_numeric_value($lead_id);
        $this->validate_lead_access($lead_id);

        $lead_info = $this->Clients_model->get_one($lead_id);
        if (!$lead_info || !$lead_info->id) {
            echo json_encode(array("success" => false, "message" => app_lang("record_not_found")));
            return;
        }

        $from_context = $this->request->getPost('from_context');
        if (!$from_context) {
            $from_context = "table";
        }

        $sort = $this->request->getPost('sort');
        $to_status_id = (int)$this->request->getPost('to_status_id');

        $current_status = $this->Lead_status_model->get_one($lead_info->lead_status_id);

        $lead_role_permissions_model = model("App\Models\Lead_role_permissions_model");
        $allowed_move_ids = $lead_role_permissions_model->get_allowed_move_status_ids($this->login_user, $lead_info->lead_status_id);

        $all_statuses = $this->Lead_status_model->get_details()->getResult();
        $allowed_statuses = array();
        $has_current = false;
        foreach ($all_statuses as $st) {
            $is_current = ((int)$st->id === (int)$lead_info->lead_status_id);
            if ($is_current) {
                $has_current = true;
                $allowed_statuses[] = $st;
            } else if ($this->login_user->is_admin || $allowed_move_ids === null || in_array((int)$st->id, $allowed_move_ids)) {
                $allowed_statuses[] = $st;
            }
        }

        // Ensure current status is always included in allowed_statuses
        if (!$has_current && $current_status && $current_status->id) {
            array_unshift($allowed_statuses, $current_status);
        }

        // If to_status_id not given (e.g. opened from table list or details), default to current status!
        if (!$to_status_id) {
            $to_status_id = (int)$lead_info->lead_status_id;
        }

        $target_status = $to_status_id ? $this->Lead_status_model->get_one($to_status_id) : $current_status;

        $qualified_staff = $to_status_id ? $lead_role_permissions_model->get_staff_with_access_to_status($to_status_id) : array();

        $view_data = array(
            "lead_info" => $lead_info,
            "current_status" => $current_status,
            "to_status_id" => $to_status_id,
            "target_status" => $target_status,
            "allowed_statuses" => $allowed_statuses,
            "qualified_staff" => $qualified_staff,
            "from_context" => $from_context,
            "sort" => $sort
        );

        return $this->template->view('leads/transfer_modal_form', $view_data);
    }

    /* get staff members who have access to a specific status */
    function get_staff_for_status($status_id = 0) {
        $status_id = (int)$status_id;
        if (!$status_id) {
            echo json_encode(array("success" => false, "staff" => array()));
            return;
        }

        $lead_role_permissions_model = model("App\Models\Lead_role_permissions_model");
        $qualified_users = $lead_role_permissions_model->get_staff_with_access_to_status($status_id);

        $staff_list = array();
        foreach ($qualified_users as $u) {
            $role_text = $u->is_admin ? "Admin" : ($u->role_title ? $u->role_title : "Staff");
            $staff_list[] = array(
                "id" => $u->id,
                "text" => $u->first_name . " " . $u->last_name . " (" . $role_text . ")"
            );
        }

        echo json_encode(array("success" => true, "staff" => $staff_list));
    }

    /* save lead transfer (status + owner + optional sort & note) */
    function save_transfer() {
        $this->check_module_availability("module_lead");

        $lead_id = (int)$this->request->getPost('lead_id');
        $to_status_id = (int)$this->request->getPost('to_status_id');
        $owner_id = (int)$this->request->getPost('owner_id');
        $from_context = $this->request->getPost('from_context');
        $sort = $this->request->getPost('sort');
        $note = $this->request->getPost('note');

        if (!$lead_id || !$to_status_id || !$owner_id) {
            echo json_encode(array("success" => false, "message" => "Please select status and assignee."));
            return;
        }

        validate_numeric_value($lead_id);
        $this->validate_lead_access($lead_id);

        $lead_info = $this->Clients_model->get_one($lead_id);
        $current_status_id = (int)$lead_info->lead_status_id;

        // Permission check: Can login user transition from current to target status?
        $lead_role_permissions_model = model("App\Models\Lead_role_permissions_model");
        if (!$lead_role_permissions_model->can_transition($this->login_user, $current_status_id, $to_status_id)) {
            echo json_encode(array("success" => false, "message" => "You are not authorized to transition this lead to the selected status."));
            return;
        }

        // Validate that assigned staff actually has access to the target status
        $qualified_users = $lead_role_permissions_model->get_staff_with_access_to_status($to_status_id);
        $qualified_ids = array_map(function($u) { return (int)$u->id; }, $qualified_users);
        if (!in_array($owner_id, $qualified_ids)) {
            echo json_encode(array("success" => false, "message" => "The selected staff member does not have access to this status."));
            return;
        }

        $data = array(
            "lead_status_id" => $to_status_id,
            "owner_id" => $owner_id
        );
        if ($sort !== null && $sort !== '') {
            $data["sort"] = $sort;
        }

        $save_id = $this->Clients_model->ci_save($data, $lead_id);

        if (!$save_id) {
            echo json_encode(array("success" => false, "message" => app_lang('error_occurred')));
            return;
        }

        $this->_log_lead_status_change($lead_id, $current_status_id, $to_status_id);

        // Save internal note if provided
        if ($note) {
            $to_status = $this->Lead_status_model->get_one($to_status_id);
            $status_title = $to_status ? $to_status->title : "Status #$to_status_id";
            $note_data = array(
                "title" => "Lead Transferred to " . $status_title,
                "description" => $note,
                "client_id" => $lead_id,
                "created_by" => $this->login_user->id,
                "created_at" => get_current_utc_time()
            );
            $this->Notes_model->ci_save($note_data);
        }

        echo json_encode(array(
            "success" => true,
            "from_context" => $from_context,
            "id" => $lead_id,
            "data" => $this->_row_data($lead_id),
            "message" => "Lead confirmed successfully."
        ));
    }

    function make_client_modal_form($lead_id = 0) {
        validate_numeric_value($lead_id);
        $this->validate_lead_access($lead_id);

        //prepare company details
        $view_data["lead_info"] = $this->make_lead_modal_form_data($lead_id);
        $view_data["lead_info"]["to_custom_field_type"] = "clients";

        //prepare contacts info
        $final_contacts = array();
        $contacts = $this->Users_model->get_all_where(array("user_type" => "lead", "deleted" => 0, "status" => "active", "client_id" => $lead_id))->getResult();

        //add custom fields for contacts
        foreach ($contacts as $contact) {
            $contact->custom_fields = $this->Custom_fields_model->get_combined_details("lead_contacts", $contact->id, $this->login_user->is_admin, $this->login_user->user_type)->getResult();

            $final_contacts[] = $contact;
        }

        $view_data["contacts"] = $final_contacts;

        $view_data["available_menus"] = get_available_menus_for_clients_dropdown();

        $team_members_dropdown = $this->Users_model->get_id_and_text_dropdown(array("first_name", "last_name"), array("deleted" => 0, "status" => "active", "user_type" => "staff"));
        $view_data['team_members_dropdown'] = json_encode($team_members_dropdown);

        return $this->template->view('leads/migration/modal_form', $view_data);
    }

    function save_as_client() {

        $client_id = $this->request->getPost('main_client_id');
        $this->validate_lead_access($client_id);

        if ($client_id) {
            //save client info
            $this->validate_submitted_data(array(
                "main_client_id" => "numeric",
                "company_name" => "required"
            ));

            $contacts = $this->Users_model->get_all_where(array("user_type" => "lead", "deleted" => 0, "status" => "active", "client_id" => $client_id))->getResult();
            $found_primary_contact = false;
            $users_data = array();

            foreach ($contacts as $contact) {
                $user_data = array();

                if ($this->request->getPost('is_primary_contact_value-' . $contact->id) && !$found_primary_contact) {
                    $user_data["is_primary_contact"] = 1;
                    $user_data['client_permissions'] = "all";
                    $found_primary_contact = true; // Flag that a primary contact has been found
                } else {
                    $user_data["is_primary_contact"] = 0;

                    $can_access_everything = $this->request->getPost('can_access_everything_' . $contact->id);
                    $specific_permissions = $this->request->getPost('specific_permissions_' . $contact->id);

                    if ($can_access_everything == 1) {
                        $user_data['client_permissions'] = 'all';
                    } else {
                        $user_data['client_permissions'] = $specific_permissions;
                    }

                    if (get_setting("disable_client_login")) {
                        $user_data['client_permissions'] = get_setting("default_permissions_for_non_primary_contact");
                    }
                }

                if (!$user_data['client_permissions']) {
                    echo json_encode(array("success" => false, 'message' => app_lang('permission_is_required')));
                    exit();
                }

                $users_data[$contact->id] = $user_data;
            }

            $company_name = $this->request->getPost('company_name');

            $client_info = $this->Clients_model->get_details(array("id" => $client_id))->getRow();

            $data = array(
                "company_name" => $company_name,
                "address" => $this->request->getPost('address'),
                "city" => $this->request->getPost('city'),
                "state" => $this->request->getPost('state'),
                "zip" => $this->request->getPost('zip'),
                "country" => $this->request->getPost('country'),
                "phone" => $this->request->getPost('phone'),
                "website" => $this->request->getPost('website'),
                "vat_number" => $this->request->getPost('vat_number'),
                "gst_number" => $this->request->getPost('gst_number'),
                "group_ids" => $this->request->getPost('group_ids') ? $this->request->getPost('group_ids') : "",
                "is_lead" => 0,
                "client_migration_date" => get_current_utc_time(),
                "last_lead_status" => $client_info->lead_status_title,
                "created_by" => $this->request->getPost('created_by') ? $this->request->getPost('created_by') : $client_info->owner_id,
                "currency_symbol" => $this->request->getPost('currency_symbol') ? $this->request->getPost('currency_symbol') : "",
                "currency" => $this->request->getPost('currency') ? $this->request->getPost('currency') : "",
                "disable_online_payment" => $this->request->getPost('disable_online_payment') ? $this->request->getPost('disable_online_payment') : 0
            );


            $data = clean_data($data);

            //check duplicate company name, if found then show an error message
            if (get_setting("disallow_duplicate_client_company_name") == "1" && $this->Clients_model->is_duplicate_company_name($company_name, $client_id)) {
                echo json_encode(array("success" => false, 'message' => app_lang("account_already_exists_for_your_company_name")));
                exit();
            }

            $save_client_id = $this->Clients_model->ci_save($data, $client_id);

            //save contacts
            if ($save_client_id) {
                log_notification("client_created_from_lead", array("client_id" => $save_client_id), $this->login_user->id);

                //save custom field for client
                if ($this->request->getPost("merge_custom_fields-$client_id")) {
                    save_custom_fields("leads", $save_client_id, 1, "staff", 0, "clients"); //need to do as admin to convert all fields. 
                }

                $contacts = $this->Users_model->get_all_where(array("user_type" => "lead", "deleted" => 0, "status" => "active", "client_id" => $client_id))->getResult();
                $found_primary_contact = false;

                foreach ($contacts as $contact) {
                    $this->validate_submitted_data(array(
                        'first_name-' . $contact->id => "required",
                        'last_name-' . $contact->id => "required",
                        'email-' . $contact->id => "required|valid_email"
                    ));

                    $user_password = $this->request->getPost('login_password-' . $contact->id);

                    $contact_data = array(
                        "first_name" => $this->request->getPost('first_name-' . $contact->id),
                        "last_name" => $this->request->getPost('last_name-' . $contact->id),
                        "phone" => $this->request->getPost('contact_phone-' . $contact->id),
                        "skype" => $this->request->getPost('skype-' . $contact->id),
                        "job_title" => $this->request->getPost('job_title-' . $contact->id),
                        "gender" => $this->request->getPost('gender-' . $contact->id),
                        "email" => trim($this->request->getPost('email-' . $contact->id)),
                        "password" => $user_password ? password_hash($user_password, PASSWORD_DEFAULT) : "",
                        "user_type" => "client"
                    );

                    $user_data = array_merge($users_data[$contact->id], $contact_data);

                    if ($this->Users_model->is_email_exists($user_data["email"], $save_client_id)) {
                        echo json_encode(array("success" => false, 'message' => app_lang('duplicate_email')));
                        exit();
                    }

                    $user_data = clean_data($user_data);

                    $save_contact_id = $this->Users_model->ci_save($user_data, $contact->id);

                    if ($save_contact_id) {
                        //save custom fields for client contacts
                        if ($this->request->getPost("merge_custom_fields-$contact->id")) {
                            save_custom_fields("lead_contacts", $save_contact_id, 1, "staff", 0, "client_contacts", $contact->id); //need to do as admin to convert all fields. 
                        }

                        if ($this->request->getPost('email_login_details-' . $contact->id) && $user_password) {
                            $email_template = $this->Email_templates_model->get_final_template("login_info", true);

                            $user_language = $contact->language;
                            $parser_data["SIGNATURE"] = get_array_value($email_template, "signature_$user_language") ? get_array_value($email_template, "signature_$user_language") : get_array_value($email_template, "signature_default");
                            $parser_data["USER_FIRST_NAME"] = $user_data["first_name"];
                            $parser_data["USER_LAST_NAME"] = $user_data["last_name"];
                            $parser_data["USER_LOGIN_EMAIL"] = $user_data["email"];
                            $parser_data["USER_LOGIN_PASSWORD"] = $user_password;
                            $parser_data["DASHBOARD_URL"] = base_url();
                            $parser_data["LOGO_URL"] = get_logo_url();

                            $message = get_array_value($email_template, "message_$user_language") ? get_array_value($email_template, "message_$user_language") : get_array_value($email_template, "message_default");
                            $subject = get_array_value($email_template, "subject_$user_language") ? get_array_value($email_template, "subject_$user_language") : get_array_value($email_template, "subject_default");

                            $message = $this->parser->setData($parser_data)->renderString($message);
                            $subject = $this->parser->setData($parser_data)->renderString($subject);

                            send_app_mail($this->request->getPost('email-' . $contact->id), $subject, $message);
                        }
                    }
                }

                echo json_encode(array("success" => true, 'redirect_to' => get_uri("clients/view/$save_client_id"), "message" => app_lang('record_saved')));
            } else {
                echo json_encode(array("success" => false, app_lang('error_occurred')));
            }
        }
    }

    /* load proposals tab  */

    function proposals($client_id) {
        validate_numeric_value($client_id);

        if ($client_id) {
            $this->validate_lead_access($client_id);
            $view_data["lead_info"] = $this->Clients_model->get_one($client_id);
            $view_data['client_id'] = $client_id;

            $view_data["custom_field_headers"] = $this->Custom_fields_model->get_custom_field_headers_for_table("proposals", $this->login_user->is_admin, $this->login_user->user_type);
            $view_data["custom_field_filters"] = $this->Custom_fields_model->get_custom_field_filters("proposals", $this->login_user->is_admin, $this->login_user->user_type);

            return $this->template->view("leads/proposals/index", $view_data);
        }
    }

    /* load contracts tab  */

    function contracts($client_id) {
        validate_numeric_value($client_id);

        if ($client_id) {
            $this->validate_lead_access($client_id);
            $view_data["lead_info"] = $this->Clients_model->get_one($client_id);
            $view_data['client_id'] = $client_id;
            $view_data["custom_field_headers"] = $this->Custom_fields_model->get_custom_field_headers_for_table("contracts", $this->login_user->is_admin, $this->login_user->user_type);
            $view_data["custom_field_filters"] = $this->Custom_fields_model->get_custom_field_filters("contracts", $this->login_user->is_admin, $this->login_user->user_type);
            return $this->template->view("leads/contracts/index", $view_data);
        }
    }

    private function _validate_excel_import_access() {
        return $this->access_only_allowed_members();
    }

    private function _get_controller_slag() {
        return "leads";
    }

    private function _get_custom_field_context() {
        return "leads";
    }

    private function _get_headers_for_import() {
        return array(
            array("name" => "name", "required" => true, "required_message" => app_lang("import_error_name_field_required")),
            array("name" => "type", "required" => true, "required_message" => app_lang("import_error_type_field_required"), "custom_validation" => function ($type, $row_data) {
                $type = trim(strtolower($type));
                if ($type !== "person" && $type !== "organization") {
                    return array("error" => app_lang("import_error_invalid_type"));
                }
            }),
            array("name" => "status"),
            array("name" => "owner"),
            array("name" => "source"),
            array("name" => "contact_first_name"),
            array("name" => "contact_last_name", "custom_validation" => function ($contact_last_name, $row_data) {
                //if there is contact first name then the contact last name is required
                if (get_array_value($row_data, "5") && !$contact_last_name) {
                    return array("error" => app_lang("import_lead_error_contact_name"));
                }
            }),
            array("name" => "contact_email"),
            array("name" => "address"),
            array("name" => "city"),
            array("name" => "state"),
            array("name" => "zip"),
            array("name" => "country"),
            array("name" => "phone"),
            array("name" => "website"),
            array("name" => "vat_number"),
            array("name" => "currency"),
            array("name" => "currency_symbol")
        );
    }

    function download_sample_excel_file() {
        $this->access_only_allowed_members();
        return $this->download_app_files(get_setting("system_file_path"), serialize(array(array("file_name" => "import-leads-sample.xlsx"))));
    }

    private function _init_required_data_before_starting_import() {

        $lead_statuses = $this->Lead_status_model->get_details()->getResult();
        $lead_statuses_id_by_title = array();
        foreach ($lead_statuses as $status) {
            $lead_statuses_id_by_title[$status->title] = $status->id;
        }


        $lead_sources = $this->Lead_source_model->get_details()->getResult();
        $lead_sources_id_by_title = array();
        foreach ($lead_sources as $source) {
            $lead_sources_id_by_title[$source->title] = $source->id;
        }


        $lead_owners = $this->Users_model->get_team_members_id_and_name()->getResult();
        $lead_owners_id_by_name = array();
        foreach ($lead_owners as $owner) {
            $lead_owners_id_by_name[$owner->user_name] = $owner->id;
        }

        $this->lead_statuses_id_by_title = $lead_statuses_id_by_title;
        $this->lead_sources_id_by_title = $lead_sources_id_by_title;
        $this->lead_owners_id_by_name = $lead_owners_id_by_name;
    }

    private function _save_a_row_of_excel_data($row_data) {
        $now = get_current_utc_time();

        $lead_data_array = $this->_prepare_lead_data($row_data);
        $lead_data = get_array_value($lead_data_array, "lead_data");
        $lead_contact_data = get_array_value($lead_data_array, "lead_contact_data");
        $custom_field_values_array = get_array_value($lead_data_array, "custom_field_values_array");

        //couldn't prepare valid data
        if (!($lead_data && count($lead_data) > 1)) {
            return false;
        }

        if (!isset($lead_data["owner_id"])) {
            $lead_data["owner_id"] = $this->login_user->id;
        }

        //found information about lead, add some additional info
        $lead_data["created_date"] = $now;
        $lead_contact_data["created_at"] = $now;

        //save lead data
        $saved_id = $this->Clients_model->ci_save($lead_data);
        if (!$saved_id) {
            return false;
        }

        //save custom fields
        $this->_save_custom_fields($saved_id, $custom_field_values_array);

        //add lead id to contact data
        $lead_contact_data["client_id"] = $saved_id;
        $this->Users_model->ci_save($lead_contact_data);
        return true;
    }

    private function _prepare_lead_data($row_data) {

        $lead_data = array("is_lead" => 1);
        $lead_contact_data = array("user_type" => "lead", "is_primary_contact" => 1);
        $custom_field_values_array = array();

        foreach ($row_data as $column_index => $value) {
            if (!$value) {
                continue;
            }

            $column_name = $this->_get_column_name($column_index);
            if ($column_name == "name") {
                $lead_data["company_name"] = $value;
            } else if ($column_name == "type") {
                $type = strtolower(trim($value));
                $lead_data["type"] = $type;
            } else if ($column_name == "contact_first_name") {
                $lead_contact_data["first_name"] = $value;
            } else if ($column_name == "contact_last_name") {
                $lead_contact_data["last_name"] = $value;
            } else if ($column_name == "contact_email") {
                $lead_contact_data["email"] = $value;
            } else if ($column_name == "status") {
                //get existing status, if not create new one and add the id

                $status_id = get_array_value($this->lead_statuses_id_by_title, $value);
                if ($status_id) {
                    $lead_data["lead_status_id"] = $status_id;
                } else {
                    $max_sort_value = $this->Lead_status_model->get_max_sort_value();
                    $status_data = array("title" => $value, "color" => "#f1c40f", "sort" => ($max_sort_value * 1 + 1));
                    $saved_status_id = $this->Lead_status_model->ci_save($status_data);
                    $lead_data["lead_status_id"] = $saved_status_id;
                    $this->lead_statuses_id_by_title[$value] = $saved_status_id;
                }
            } else if ($column_name == "owner") {
                $owner_id = get_array_value($this->lead_owners_id_by_name, $value);
                if ($owner_id) {
                    $lead_data["owner_id"] = $owner_id;
                } else {
                    $lead_data["owner_id"] = $this->login_user->id;
                }
            } else if ($column_name == "source") {
                //get existing source, if not create new one and add the id

                $source_id = get_array_value($this->lead_sources_id_by_title, $value);
                if ($source_id) {
                    $lead_data["lead_source_id"] = $source_id;
                } else {
                    $max_sort_value = $this->Lead_source_model->get_max_sort_value();
                    $source_data = array("title" => $value, "sort" => ($max_sort_value * 1 + 1));
                    $saved_source_id = $this->Lead_source_model->ci_save($source_data);
                    $lead_data["lead_status_id"] = $saved_source_id;
                    $this->lead_sources_id_by_title[$value] = $saved_source_id;
                }
            } else if (strpos($column_name, 'cf') !== false) {
                $this->_prepare_custom_field_values_array($column_name, $value, $custom_field_values_array);
            } else {
                $lead_data[$column_name] = $value;
            }
        }

        return array(
            "lead_data" => $lead_data,
            "lead_contact_data" => $lead_contact_data,
            "custom_field_values_array" => $custom_field_values_array
        );
    }

    function converted_to_client_report() {
        $this->_validate_leads_report_access();

        $view_data["lead_statuses"] = $this->Lead_status_model->get_details()->getResult();
        $view_data['sources_dropdown'] = json_encode($this->_get_sources_dropdown());
        $view_data['owners_dropdown'] = json_encode($this->_get_owners_dropdown("filter"));
        $view_data['labels_dropdown'] = json_encode($this->make_labels_dropdown("client", "", true));

        return $this->template->rander("leads/reports/converted_to_client", $view_data);
    }

    function converted_to_client_charts_data() {

        $this->_validate_leads_report_access();

        $start_date = $this->request->getPost("start_date");
        $options = array(
            "start_date" => $start_date,
            "end_date" => $this->request->getPost("end_date"),
            "owner_id" => $this->request->getPost("owner_id"),
            "source_id" => $this->request->getPost("source_id"),
            "date_range_type" => $this->request->getPost("date_range_type")
        );

        $days_of_month = date("t", strtotime($start_date));

        $day_wise_data = $this->_converted_to_client_chart_day_wise_data($options, $days_of_month);

        $view_data["day_wise_labels"] = json_encode($day_wise_data['labels']);
        $view_data["day_wise_data"] = json_encode($day_wise_data['data']);

        $view_data["month"] = strtolower(date("F", strtotime($start_date)));

        $owner_wise_data = $this->_converted_to_client_chart_owner_wise_data($options);

        $view_data["owner_wise_labels"] = json_encode($owner_wise_data['labels']);
        $view_data["owner_wise_data"] = json_encode($owner_wise_data['data']);

        $source_wise_data = $this->_converted_to_client_chart_source_wise_data($options);

        $view_data["source_wise_labels"] = json_encode($source_wise_data['labels']);
        $view_data["source_wise_data"] = json_encode($source_wise_data['data']);

        return $this->template->view("leads/reports/converted_to_client_monthly_chart", $view_data);
    }

    private function _converted_to_client_chart_day_wise_data($options, $days_of_month) {
        $data_array = array();
        $labels = array();
        $converted_to_client = array();

        $options["group_by"] = "created_date";
        $converted_result = $this->Clients_model->get_converted_to_client_statistics($options)->getResult();

        for ($i = 1; $i <= $days_of_month; $i++) {
            $converted_to_client[$i] = 0;
        }

        foreach ($converted_result as $value) {
            $converted_to_client[$value->day * 1] = $value->total_converted ? $value->total_converted : 0;
        }

        foreach ($converted_to_client as $value) {
            $data_array[] = $value;
        }

        for ($i = 1; $i <= $days_of_month; $i++) {
            $labels[] = $i;
        }

        return array("labels" => $labels, "data" => $data_array);
    }

    private function _converted_to_client_chart_owner_wise_data($options) {

        $options["group_by"] = "owner_id";
        $converted_result = $this->Clients_model->get_converted_to_client_statistics($options)->getResult();

        $labels_array = array();
        $data_array = array();

        foreach ($converted_result as $value) {
            $labels_array[] = $value->owner_name;
            $data_array[] = $value->total_converted ? $value->total_converted : 0;
        }

        return array("labels" => $labels_array, "data" => $data_array);
    }

    private function _converted_to_client_chart_source_wise_data($options) {

        $options["group_by"] = "source_id";
        $converted_result = $this->Clients_model->get_converted_to_client_statistics($options)->getResult();

        $labels_array = array();
        $data_array = array();

        foreach ($converted_result as $value) {
            $labels_array[] = $value->title;
            $data_array[] = $value->total_converted ? $value->total_converted : 0;
        }
        return array("labels" => $labels_array, "data" => $data_array);
    }

    function team_members_summary() {
        $this->_validate_leads_report_access();

        $view_data["lead_statuses"] = $this->Lead_status_model->get_details()->getResult();
        $view_data['sources_dropdown'] = json_encode($this->_get_sources_dropdown());
        $view_data['labels_dropdown'] = json_encode($this->make_labels_dropdown("client", "", true));

        return $this->template->view("leads/reports/team_members_summary", $view_data);
    }

    function team_members_summary_data() {
        $this->_validate_leads_report_access();

        $options = array(
            "created_date_from" => $this->request->getPost("created_date_from"),
            "created_date_to" => $this->request->getPost("created_date_to"),
            "source_id" => $this->request->getPost("source_id"),
            "label_id" => $this->request->getPost("label_id")
        );

        $list_data = $this->Clients_model->get_leads_team_members_summary($options)->getResult();

        $lead_statuses = $this->Lead_status_model->get_details()->getResult();
        $result_data = array();
        foreach ($list_data as $data) {
            $result_data[] = $this->_make_team_members_summary_row($data, $lead_statuses);
        }

        $result["data"] = $result_data;

        echo json_encode($result);
    }

    private function _make_team_members_summary_row($data, $lead_statuses) {

        $image_url = get_avatar($data->image);
        $member = "<span class='avatar avatar-xs mr10'><img src='$image_url' alt=''></span> $data->team_member_name";

        $row_data = array(
            get_team_member_profile_link($data->team_member_id, $member),
        );

        $status_total_meta = $data->status_total_meta ? $data->status_total_meta : "";
        $statuses_meta = explode(",", $status_total_meta);
        $status_total_array = array();
        foreach ($statuses_meta as $meta) {
            $status_total = explode("_", $meta);
            $status_total_array[get_array_value($status_total, 0)] = get_array_value($status_total, 1);
        }

        foreach ($lead_statuses as $status) {
            $total = get_array_value($status_total_array, $status->id);
            $row_data[] = $total ? $total : 0;
        }

        return $row_data;
    }

    private function _log_lead_status_change($lead_id, $from_status_id, $to_status_id) {
        if (!$lead_id || !$to_status_id || (int)$from_status_id === (int)$to_status_id) {
            return;
        }
        try {
            $lead_status_logs_model = model("App\Models\Lead_status_logs_model");
            $lead_status_logs_model->log_status_change($lead_id, $this->login_user->id, $from_status_id, $to_status_id);
        } catch (\Throwable $e) {
            // Silently ignore if log table is not yet migrated
        }
    }

    function user_handle_lead_report() {
        $this->_validate_leads_report_access();

        $view_data["lead_statuses"] = $this->Lead_status_model->get_details()->getResult();
        $view_data['users_dropdown'] = json_encode($this->_get_owners_dropdown("filter"));

        // Roles dropdown
        $roles = $this->Roles_model->get_details()->getResult();
        $roles_dropdown = array(array("id" => "", "text" => "- " . app_lang("role") . " -"));
        foreach ($roles as $role) {
            $roles_dropdown[] = array("id" => $role->id, "text" => $role->title);
        }
        $view_data['roles_dropdown'] = json_encode($roles_dropdown);

        // Statuses dropdown
        $statuses_dropdown = array(array("id" => "", "text" => "- " . app_lang("status") . " -"));
        foreach ($view_data["lead_statuses"] as $st) {
            $statuses_dropdown[] = array("id" => $st->id, "text" => $st->title);
        }
        $view_data['statuses_dropdown'] = json_encode($statuses_dropdown);

        $view_data['sources_dropdown'] = json_encode($this->_get_sources_dropdown());
        $lead_countries_model = model("App\Models\Lead_countries_model");
        $view_data['countries_filter_dropdown'] = json_encode($lead_countries_model->get_country_filter_dropdown());
        $view_data['labels_dropdown'] = json_encode($this->make_labels_dropdown("client", "", true));

        return $this->template->view("leads/reports/user_handle_lead", $view_data);
    }

    function user_handle_lead_report_data() {
        $this->_validate_leads_report_access();

        $options = array(
            "date_from" => $this->request->getPost("date_from"),
            "date_to" => $this->request->getPost("date_to"),
            "user_id" => $this->request->getPost("user_id"),
            "role_id" => $this->request->getPost("role_id"),
            "status_id" => $this->request->getPost("status_id"),
            "source_id" => $this->request->getPost("source_id"),
            "preferred_country" => $this->request->getPost("preferred_country"),
            "label_id" => $this->request->getPost("label_id")
        );

        $lead_status_logs_model = model("App\Models\Lead_status_logs_model");
        $list_data = $lead_status_logs_model->get_user_handled_leads_summary($options)->getResult();

        $lead_statuses = $this->Lead_status_model->get_details()->getResult();
        $result_data = array();
        foreach ($list_data as $data) {
            $result_data[] = $this->_make_user_handle_lead_row($data, $lead_statuses);
        }

        echo json_encode(array("data" => $result_data));
    }

    private function _make_user_handle_lead_row($data, $lead_statuses) {
        $image_url = get_avatar($data->image);
        $member = "<span class='avatar avatar-xs mr10'><img src='$image_url' alt=''></span> " . $data->user_name;
        $role_name = $data->is_admin ? app_lang("admin") : ($data->role_title ? $data->role_title : "-");

        $row_data = array(
            get_team_member_profile_link($data->user_id, $member),
            $role_name,
            (int)$data->total_handled_leads,
            (int)$data->total_status_changes
        );

        $status_total_meta = $data->status_total_meta ? $data->status_total_meta : "";
        $statuses_meta = $status_total_meta ? explode(",", $status_total_meta) : array();
        $status_total_array = array();
        foreach ($statuses_meta as $meta) {
            $status_total = explode("_", $meta);
            $status_total_array[get_array_value($status_total, 0)] = get_array_value($status_total, 1);
        }

        foreach ($lead_statuses as $status) {
            $total = get_array_value($status_total_array, $status->id);
            $row_data[] = $total ? (int)$total : 0;
        }

        return $row_data;
    }

    /* batch update modal form */

    function batch_update_modal_form() {
        $this->access_only_allowed_members();
        $lead_ids = $this->request->getPost("ids");
        $view_data["lead_ids"] = clean_data($lead_ids);

        $view_data["owners_dropdown"] = $this->_get_owners_dropdown();

        $lead_status = array();
        $statuses = $this->Lead_status_model->get_details()->getResult();
        foreach ($statuses as $status) {
            $lead_status[] = array("id" => $status->id, "text" => $status->title);
        }
        $view_data['lead_statuses_dropdown'] = $lead_status;

        $lead_source = array();
        $sources = $this->Lead_source_model->get_details()->getResult();
        foreach ($sources as $source) {
            $lead_source[] = array("id" => $source->id, "text" => $source->title);
        }
        $view_data['sources_dropdown'] = $lead_source;

        //prepare label suggestions
        $view_data['label_suggestions'] = $this->make_labels_dropdown("client");

        return $this->template->view('leads/batch_update_modal_form', $view_data);
    }

    /* save batch update */

    function save_batch_update() {
        $this->access_only_allowed_members();

        $batch_fields = $this->request->getPost("batch_fields");
        if ($batch_fields) {
            $allowed_fields = array("lead_status_id", "owner_id", "lead_source_id", "labels");

            $fields_array = explode('-', $batch_fields);

            $data = array();
            foreach ($fields_array as $field) {
                if (in_array($field, $allowed_fields)) {
                    $value = $this->request->getPost($field);
                    $data[$field] = $value;

                    if ($field == "labels") {
                        validate_list_of_numbers($value);
                    }
                }
            }

            $data = clean_data($data);

            $lead_ids = $this->request->getPost("lead_ids");
            if ($lead_ids) {
                $lead_ids_array = explode('-', $lead_ids);

                foreach ($lead_ids_array as $id) {
                    $this->validate_lead_access($id);
                    $old_status_id = 0;
                    if (isset($data["lead_status_id"])) {
                        $existing_batch_lead = $this->Clients_model->get_one($id);
                        $old_status_id = $existing_batch_lead ? (int)$existing_batch_lead->lead_status_id : 0;
                    }
                    $this->Clients_model->ci_save($data, $id);
                    if (isset($data["lead_status_id"])) {
                        $this->_log_lead_status_change($id, $old_status_id, $data["lead_status_id"]);
                    }
                }

                echo json_encode(array("success" => true, 'message' => app_lang('record_saved')));
            }
        } else {
            echo json_encode(array('success' => false, 'message' => app_lang('no_field_has_selected')));
            return false;
        }
    }

    /* delete selected leads */

    function delete_selected_leads() {
        $this->access_only_allowed_members();
        $lead_ids = $this->request->getPost("ids");
        if ($lead_ids) {
            $lead_ids_array = explode('-', $lead_ids);

            foreach ($lead_ids_array as $id) {
                $this->validate_lead_access($id);
                if ($this->Clients_model->delete_client_and_sub_items($id)) {
                    $is_success = true;
                } else {
                    $is_success = false;
                }
            }

            if ($is_success) {
                echo json_encode(array("success" => true, 'message' => app_lang('record_deleted')));
            } else {
                echo json_encode(array("success" => false, 'message' => app_lang('record_cannot_be_deleted')));
            }
        }
    }

    function overview($lead_id) {
        validate_numeric_value($lead_id);
        $this->validate_lead_access($lead_id);

        $view_data = $this->make_access_permissions_view_data();

        $view_data['lead_id'] = $lead_id;
        $lead_info = $this->Clients_model->get_details(array("id" => $lead_id))->getRow();

        $view_data['lead_info'] = $lead_info;
        $view_data['lead_labels'] = make_labels_view_data($lead_info->labels_list, false, false, "rounded-pill");
        $view_data["lead_overview_info"] = $this->Clients_model->get_client_overview_info($lead_id);

        $view_data['custom_fields_list'] = $this->Custom_fields_model->get_combined_details("leads", $lead_id, $this->login_user->is_admin, $this->login_user->user_type)->getResult();
        $view_data["custom_field_headers_of_lead_contacts"] = $this->Custom_fields_model->get_custom_field_headers_for_table("lead_contacts", $this->login_user->is_admin, $this->login_user->user_type);
        $view_data["custom_field_headers_of_tasks"] = $this->Custom_fields_model->get_custom_field_headers_for_table("tasks", $this->login_user->is_admin, $this->login_user->user_type);

        $view_data['calendar_filter_dropdown'] = $this->get_calendar_filter_dropdown("lead");
        $view_data['event_labels_dropdown'] = json_encode($this->make_labels_dropdown("event", "", true, app_lang("event") . " " . strtolower(app_lang("label"))));

        $lead_role_permissions_model = model("App\Models\Lead_role_permissions_model");
        $all_statuses_dropdown = $this->Lead_status_model->get_id_and_text_dropdown(array("title"));
        if (!$this->login_user->is_admin && $lead_info->lead_status_id) {
            $current_status_id = (int)$lead_info->lead_status_id;
            $allowed_move_ids = $lead_role_permissions_model->get_allowed_move_status_ids($this->login_user, $current_status_id);

            if ($allowed_move_ids !== null) {
                $filtered_lead_statuses = array();
                foreach ($all_statuses_dropdown as $st_opt) {
                    $st_id = is_object($st_opt) ? (int)$st_opt->id : (int)get_array_value($st_opt, "id");
                    if ($st_id === $current_status_id || in_array($st_id, $allowed_move_ids)) {
                        $filtered_lead_statuses[] = $st_opt;
                    }
                }
                $view_data['lead_statuses'] = $filtered_lead_statuses;
            } else {
                $view_data['lead_statuses'] = $all_statuses_dropdown;
            }
        } else {
            $view_data['lead_statuses'] = $all_statuses_dropdown;
        }

        $view_data['team_members_dropdown'] = $this->Users_model->get_id_and_text_dropdown(array("first_name", "last_name"), array("deleted" => 0, "status" => "active", "user_type" => "staff"));
        $view_data['lead_sources'] = $this->Lead_source_model->get_id_and_text_dropdown(array("title"));
        $view_data['label_suggestions'] = $this->make_labels_dropdown("client", $lead_info->labels);

        $view_data['managers'] = render_user_list($lead_info->manager_list, false);

        $view_type = $this->request->getPost("view_type");

        if ($view_type == "lead_meta") {
            echo json_encode(array(
                "success" => true,
                "lead_info" => $this->template->view("leads/lead_info",  $view_data),
                "lead_custom_fields_info" => $this->template->view("leads/lead_custom_fields_info",  $view_data)
            ));
        } else {
            return $this->template->view("leads/overview", $view_data);
        }
    }

    private function make_access_permissions_view_data() {
        $access_info = $this->get_access_info("estimate");
        $view_data["show_estimate_info"] = (get_setting("module_estimate") && $access_info->access_type == "all") ? true : false;

        $view_data["show_estimate_request_info"] = (get_setting("module_estimate_request") && $access_info->access_type == "all") ? true : false;

        $access_contract = $this->get_access_info("contract");
        $view_data["show_contract_info"] = (get_setting("module_contract") && $access_contract->access_type == "all") ? true : false;

        $access_info = $this->get_access_info("proposal");
        $view_data["show_proposal_info"] = (get_setting("module_proposal") && $access_info->access_type == "all") ? true : false;

        /*
        $access_info = $this->get_access_info("ticket");
        $view_data["show_ticket_info"] = (get_setting("module_ticket") && $access_info->access_type == "all") ? true : false;
        */

        $view_data["show_ticket_info"] = false; //don't show tickets for now.

        $view_data["show_note_info"] = (get_setting("module_note")) ? true : false;
        $view_data["show_event_info"] = (get_setting("module_event")) ? true : false;

        return $view_data;
    }

    function update_lead_info($id = 0, $data_field = "") {
        if (!$id) {
            return false;
        }

        validate_numeric_value($id);
        $this->validate_lead_access($id);

        $value = $this->request->getPost('value');

        if ($data_field == "lead_status_id" || $data_field == "status") {
            $lead_info = $this->Clients_model->get_one($id);
            $current_status_id = (int)$lead_info->lead_status_id;
            $new_status_id = (int)$value;

            $lead_role_permissions_model = model("App\Models\Lead_role_permissions_model");
            if (!$lead_role_permissions_model->can_transition($this->login_user, $current_status_id, $new_status_id)) {
                echo json_encode(array("success" => false, "message" => "You are not authorized to transition this lead to the selected status."));
                return false;
            }
            $data_field = "lead_status_id";
        }

        if ($data_field == "labels" || $data_field == "managers") {
            validate_list_of_numbers($value);
            $data = array(
                $data_field => $value
            );
        } else {
            $data = array(
                $data_field => $value
            );
        }

        $data = clean_data($data);

        $save_id = $this->Clients_model->ci_save($data, $id);
        if (!$save_id) {
            echo json_encode(array("success" => false, app_lang('error_occurred')));
            return false;
        }

        if ($data_field == "lead_status_id" && isset($current_status_id) && isset($new_status_id)) {
            $this->_log_lead_status_change($id, $current_status_id, $new_status_id);
        }

        $success_array = array("success" => true, 'id' => $save_id, "message" => app_lang('record_saved'));

        echo json_encode($success_array);
    }
}

/* End of file leads.php */
/* Location: ./app/controllers/leads.php */