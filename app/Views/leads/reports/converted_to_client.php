<?php echo get_reports_topbar(); ?>

<div id="page-content" class="page-wrapper clearfix grid-button">
    <div class="card clearfix">
        <ul id="leads-reports-tabs" data-bs-toggle="ajax-tab" class="nav nav-tabs bg-white inner scrollable-tabs" role="tablist">
            <li class="title-tab"><h4 class="pl15 pt10 pr15"><?php echo app_lang("leads"); ?></h4></li>
            <li><a role="presentation" data-bs-toggle="tab" href="javascript:;" data-bs-target="#team-members-summary-tab"><?php echo app_lang('team_members_summary'); ?></a></li>
            <?php /* <li><a role="presentation" data-bs-toggle="tab" href="<?php echo_uri("leads/user_handle_lead_report"); ?>" data-bs-target="#user-handle-lead-tab"><?php echo app_lang('user_handle_lead'); ?></a></li> */ ?>
        </ul>

        <div class="tab-content">
            <div role="tabpanel" class="tab-pane fade" id="team-members-summary-tab">
                <?php echo view("leads/reports/team_members_summary"); ?>
            </div>
            <?php /* <div role="tabpanel" class="tab-pane fade" id="user-handle-lead-tab"></div> */ ?>
        </div>
    </div>
</div>