<div class="table-responsive">
    <table id="user-handle-lead-table" class="display" width="100%">
    </table>
</div>

<?php
$columns = array(
    array("title" => "User", "class" => "all w175"),
    array("title" => app_lang("role"), "class" => "w125"),
    array("title" => "Handled Leads", "class" => "text-right w100"),
    array("title" => "Status Changes", "class" => "text-right w100")
);
$export_columns = array(0, 1, 2, 3);
$summation = array(
    array("column" => 2, "dataType" => "number"),
    array("column" => 3, "dataType" => "number")
);

$col_idx = 4;
foreach ($lead_statuses as $status) {
    $columns[] = array("title" => $status->title, "class" => "text-right");
    $export_columns[] = $col_idx;
    $summation[] = array("column" => $col_idx, "dataType" => "number");
    $col_idx++;
}
?>

<script type="text/javascript">
    $(document).ready(function () {
        $("#user-handle-lead-table").appTable({
            source: '<?php echo_uri("leads/user_handle_lead_report_data") ?>',
            rangeDatepicker: [{
                startDate: {name: "date_from", value: ""},
                endDate: {name: "date_to", value: ""},
                showClearButton: true,
                label: "<?php echo app_lang('date'); ?>",
                ranges: ['today', 'yesterday', 'last_7_days', 'last_30_days', 'this_month', 'last_month', 'this_year', 'last_year']
            }],
            filterDropdown: [
                {name: "user_id", class: "w200", options: <?php echo $users_dropdown; ?>},
                {name: "role_id", class: "w175", options: <?php echo $roles_dropdown; ?>},
                {name: "status_id", class: "w175", options: <?php echo $statuses_dropdown; ?>},
                {name: "source_id", class: "w175", options: <?php echo $sources_dropdown; ?>},
                {name: "preferred_country", class: "w175", options: <?php echo $countries_filter_dropdown; ?>},
                {name: "label_id", class: "w175", options: <?php echo $labels_dropdown; ?>}
            ],
            order: [[2, "desc"]],
            columns: <?php echo json_encode($columns); ?>,
            printColumns: <?php echo json_encode($export_columns); ?>,
            xlsColumns: <?php echo json_encode($export_columns); ?>,
            summation: <?php echo json_encode($summation); ?>
        });
    });
</script>

