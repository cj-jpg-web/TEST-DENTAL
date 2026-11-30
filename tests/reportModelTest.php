<?php
require_once __DIR__ . '/../config/conn.php';
require_once __DIR__ . '/../apps/models/reportModel.php';
require_once __DIR__ . '/../apps/models/analyticsModel.php';
function reportExpect(bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
    echo "PASS: {$message}\n";
}

foreach (['day'=>['2024-02-29','2024-02-29'], 'week'=>['2024-02-26','2024-03-03'],
    'month'=>['2024-02-01','2024-02-29'], 'year'=>['2024-01-01','2024-12-31']] as $period=>$expected) {
    $f = ReportModel::normalizeFilters(['period'=>$period, 'reference_date'=>'2024-02-29']);
    reportExpect([$f['date_from'],$f['date_to']] === $expected, "$period period handles leap years and Monday-based weeks");
}
$crossYear = ReportPeriod::normalize(['period'=>'week','reference_date'=>'2021-01-01']);
reportExpect($crossYear['date_from']==='2020-12-28' && $crossYear['date_to']==='2021-01-03', 'Weeks cross calendar years correctly');
foreach ([['period'=>'bad'], ['date_from'=>'2026-02-30'], ['date_from'=>'2026-02-10','date_to'=>'2026-02-01'],
    ['date_from'=>'2000-01-01','date_to'=>'2026-01-01']] as $invalid) {
    try { ReportModel::normalizeFilters($invalid); throw new RuntimeException('Invalid filter accepted'); }
    catch (InvalidArgumentException $e) { reportExpect(true, 'Invalid period/date/range rejected'); }
}
reportExpect(ReportModel::normalizeFilters(['report_type'=>'collections','service_id'=>1,'status'=>'Completed'])['service_id']===null, 'Collections ignore irrelevant service and status filters');

$conn = (new Database())->connect();
if (!$conn) throw new RuntimeException('Database unavailable');
$conn->beginTransaction();
try {
    $conn->exec("INSERT INTO clinics(clinic_name,clinic_address,clinic_contact,embed_url) VALUES('Report QA fixture','QA only','','')");
    $clinic = (int) $conn->lastInsertId();
    $services = $conn->query('SELECT service_id, service_name FROM services ORDER BY service_id LIMIT 2')->fetchAll(PDO::FETCH_ASSOC);
    reportExpect(count($services)===2, 'Two existing services are available for fixtures');
    $conn->prepare("INSERT INTO schedules(clinic_id,sched_date,max_appointments) VALUES(?,'2001-02-03',20)")->execute([$clinic]);
    $schedule = (int) $conn->lastInsertId();
    $ids=[]; $billings=[];
    foreach (['Completed','Completed','Cancelled','Rejected','No-show','Treatment Postponed','Pending Review'] as $index=>$status) {
        $conn->prepare("INSERT INTO patients(firstname,lastname,created_at) VALUES('Report','QA','2001-02-03 08:00:00')")->execute();
        $patient = (int) $conn->lastInsertId();
        $conn->prepare('INSERT INTO appointments(patient_id,clinic_id,schedule_id,date,status,completed_at) VALUES(?,?,?,?,?,?)')
            ->execute([$patient,$clinic,$schedule,'2001-02-03',$status,$status==='Completed' ? '2001-02-03 12:00:00' : null]);
        $ids[]=$id=(int)$conn->lastInsertId();
        $conn->prepare('INSERT INTO appointment_services(appointment_id,service_id) VALUES(?,?)')->execute([$id,$services[0]['service_id']]);
        if ($index<2) {
            $conn->prepare("INSERT INTO appointment_billings(appointment_id,actual_service_amount,deposit_applied,remaining_balance,cash_received,payment_status,recorded_at,paid_at) VALUES(?,?,?,?,?,'Paid','2001-02-04 09:00:00','2001-02-04 09:00:00')")
                ->execute([$id,$index===0?1000:500,$index===0?400:0,$index===0?600:500,$index===0?800:500]);
            $billings[]=$billing=(int)$conn->lastInsertId();
            $conn->prepare('INSERT INTO appointment_billing_items(billing_id,service_id,service_name_snapshot,quantity,unit_price,billing_unit) VALUES(?,?,?,?,?,?)')
                ->execute([$billing,$services[0]['service_id'],$services[0]['service_name'],2,$index===0?300:250,'service']);
            if ($index===0) $conn->prepare('INSERT INTO appointment_billing_items(billing_id,service_id,service_name_snapshot,quantity,unit_price,billing_unit) VALUES(?,?,?,?,?,?)')
                ->execute([$billing,$services[1]['service_id'],$services[1]['service_name'],1,400,'tooth']);
        }
    }
    $conn->prepare("INSERT INTO appointment_deposits(appointment_id,amount,status,refunded_at) VALUES(?,100,'Refunded','2001-02-04 10:00:00')")->execute([$ids[2]]);
    $conn->prepare("INSERT INTO appointment_deposits(appointment_id,amount,status,transferred_at) VALUES(?,400,'Transferred','2001-02-04 10:00:00')")->execute([$ids[3]]);
    $model = new ReportModel($conn);
    $input=['date_from'=>'2001-02-01','date_to'=>'2001-02-28','clinic_id'=>$clinic];
    $f=ReportModel::normalizeFilters($input);
    $r=$model->getReport($f);
    reportExpect($r['metrics']['Appointments']===7 && $r['metrics']['Cancelled']===1 && $r['metrics']['Rejected']===1 && $r['metrics']['Postponed']===1 && $r['metrics']['No-shows']===1 && $r['metrics']['Pending review']===1, 'Appointment outcomes remain separate and pending review is correct');
    $util=$model->getClinicUtilizationReport(ReportModel::normalizeFilters($input+['report_type'=>'utilization']));
    reportExpect((int)$util[0]['cancelled']===1 && (int)$util[0]['rejected']===1, 'Utilization keeps cancellations and rejections separate');
    reportExpect(count($model->getAppointmentReport(ReportModel::normalizeFilters($input+['status'=>'No-show'])))===1, 'Appointment status filter supports no-shows');
    $r=$model->getReport(ReportModel::normalizeFilters($input+['report_type'=>'collections']));
    reportExpect($r['metrics']['Net collections']==='PHP 1,400.00' && $r['metrics']['Balance collected']==='PHP 1,100.00' && count($r['table'])===3, 'Collections reuse Billing Summary totals, count refunds and exclude change and transfers');
    $csv=$model->getReport(ReportModel::normalizeFilters($input+['report_type'=>'collections']),true);
    reportExpect($csv['metrics']['Net collections']==='1400.00', 'CSV money uses numeric decimal values in PHP currency');
    $r=$model->getReport(ReportModel::normalizeFilters($input+['report_type'=>'treatments']));
    reportExpect($r['metrics']['Completed visits']===2 && $r['metrics']['Treatment value']==='PHP 1,500.00', 'Treatment report counts distinct finalized visits and actual line totals');
    $r=$model->getTreatmentReport(ReportModel::normalizeFilters($input+['report_type'=>'treatments','service_id'=>$services[0]['service_id']]));
    reportExpect(count($r)===1 && (int)$r[0]['visits']===2 && (float)$r[0]['quantity']===4.0, 'Procedure frequency separates visit count from quantity and supports service filtering');
    $day=['date_from'=>'2001-02-03','date_to'=>'2001-02-03','clinic_id'=>$clinic];
    reportExpect(count($model->getCollectionsReport(ReportModel::normalizeFilters($day+['report_type'=>'collections'])))===0, 'Collections use payment date rather than appointment date');
    reportExpect(count($model->getTreatmentReport(ReportModel::normalizeFilters($day+['report_type'=>'treatments'])))===2, 'Treatments use completion date rather than settlement date');
    $conn->prepare('INSERT INTO appointment_billing_items(billing_id,service_id,service_name_snapshot,quantity,unit_price) VALUES(?,?,?,?,NULL)')
        ->execute([$billings[0],null,'Legacy QA price missing',1]);
    $r=$model->getReport(ReportModel::normalizeFilters($input+['report_type'=>'treatments']));
    reportExpect(str_contains($r['metrics']['Treatment value'],'Unavailable'), 'Missing legacy prices are not invented or silently counted as zero');
    foreach (['week','month','year'] as $group) {
        $f=AnalyticsModel::normalizeFilters($input+['group_by'=>$group]);
        $analytics=new AnalyticsModel($conn); $data=$analytics->getDashboardData($f);
        reportExpect(array_sum(array_column($data['appointment_trend'],'value'))===7, "$group grouping preserves appointment totals");
        $bucket=array_values(array_filter($data['appointment_trend'],fn($b)=>$b['value']>0))[0]['bucket'];
        reportExpect($analytics->getDrilldown($f,'date',$bucket)['pagination']['total']===7, "$group appointment bucket drill-down agrees with chart");
        reportExpect($analytics->getDrilldown($f,'patient_bucket',$bucket)['pagination']['total']===7, "$group patient drill-down is clipped to selected dates");
    }
    $empty=$model->getReport(ReportModel::normalizeFilters(['report_type'=>'treatments','date_from'=>'1990-01-01','date_to'=>'1990-01-01','clinic_id'=>$clinic]));
    reportExpect($empty['table']===[] && $empty['metrics']['Completed visits']===0, 'Empty report returns honest zero totals');
} finally { if ($conn->inTransaction()) $conn->rollBack(); }
