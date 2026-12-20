<?php
require_once __DIR__.'/backend/authorization.php';
require_once __DIR__.'/backend/db.php';
require_once __DIR__.'/backend/csrf.php';
require_once __DIR__.'/backend/booking-helper.php';
requireCustomer();
require_once __DIR__.'/backend/late-policy.php';runLatePolicySweep($conn); // auto-cancel bookings past the late grace period
require_once __DIR__.'/backend/technician-helper.php';runTechnicianSweep($conn); // fill schedules ahead and send technician reminders

require_once __DIR__.'/backend/qrph-helper.php';
$qrAvailable=qrphEnabled($conn);
require_once __DIR__.'/backend/paypal-helper.php';$paypalOn=paypalEnabled($conn);
$uid=(int)$_SESSION['user_id'];
$cutoff=(int)getSetting($conn,'customer_cancel_cutoff_minutes','15');
require_once __DIR__.'/backend/faculty.php';
$q=mb_substr(trim((string)($_GET['q']??'')),0,120);
$page=min(10000,max(1,(int)($_GET['page']??1)));$args=[$uid];
$where='b.user_id=?';
if($q!==''){$where.=" AND (LOWER(b.service_type) LIKE ? OR LOWER(b.status) LIKE ? OR LOWER(COALESCE(p.status,b.payment_status)) LIKE ? OR CAST(b.booking_date AS CHAR(10)) LIKE ? OR EXISTS (SELECT 1 FROM booking_items bi WHERE bi.booking_id=b.id AND LOWER(bi.service_name) LIKE ?))";for($i=0;$i<5;$i++)$args[]='%'.mb_strtolower($q).'%';}
$count=facultyQuery($conn,'SELECT COUNT(*) n FROM bookings b LEFT JOIN payments p ON p.booking_id=b.id WHERE '.$where,$args);
$totalRows=(int)$count[0]['n'];$perPage=8;$pages=max(1,(int)ceil($totalRows/$perPage));$page=min($page,$pages);$offset=($page-1)*$perPage;
$historyRows=facultyQuery($conn,"SELECT b.*,p.method AS p_method,p.status AS p_status,p.gateway AS p_gateway,p.reference_number,b.service_type services FROM bookings b LEFT JOIN payments p ON p.booking_id=b.id WHERE ".$where." ORDER BY b.created_at DESC,b.id DESC LIMIT ".$perPage." OFFSET ".$offset,$args);

?>
<!doctype html><html lang="en"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Booking History | Oh My Gracious</title><link rel="stylesheet" href="css/style.css?v=pref1"><link rel="icon" href="/favicon.ico" sizes="any"><link rel="icon" type="image/png" href="/assets/favicon-32.png"><link rel="apple-touch-icon" href="/assets/apple-touch-icon.png"></head><body>
<?php require __DIR__.'/includes/customer-nav.php'; ?>
<main class="page-wrap"><div class="page-heading"><div><h1>Booking history</h1><p>View payment details and manage appointments before they begin.</p></div><a class="btn primary" href="booking.php">Book a visit</a></div>
<div class="alert info"><strong>Cancellation deadline:</strong> <?= (int)$cutoff ?> minutes before appointment start. Once an appointment starts, is checked in, or online checkout has begun, use salon staff support. <strong>Online payments are normally non-refundable for customer-initiated cancellations, except as required by law.</strong></div>
<?php if(isset($_GET['created'])):?><div class="alert success">Booking request submitted successfully.<?php if($qrAvailable):?> To confirm it faster, tap <strong>Pay online</strong> below and pay with QR Ph. Staff verify the payment and confirm your booking. You can also pay at the salon.<?php endif;?></div><?php endif;?>
<?php if(isset($_GET['cancelled'])):?><div class="alert success">Booking cancelled.</div><?php endif;?>
<?php if(!empty($_GET['error'])):?><div class="alert error"><?=h((string)$_GET['error'])?></div><?php endif;?>
<form class="filter-bar" method="get" action="booking-history.php" data-live-search><label for="historySearch">Search bookings</label><input id="historySearch" type="search" name="q" value="<?=h($q)?>" placeholder="Service, date, appointment or payment status"><button class="btn secondary">Search</button></form>
<div data-search-results><p role="status"><?= $totalRows ?> bookings · Page <?= $page ?> of <?= $pages ?></p><div class="table-card"><div class="table-scroll"><table class="stack-on-phone"><thead><tr><th>When</th><th>Services</th><th>Total</th><th>Appointment</th><th>Payment</th><th>Actions</th></tr></thead><tbody>
<?php if(!$historyRows):?><tr><td colspan="6" class="empty-cell">No bookings yet.</td></tr><?php endif;?>
<?php $hid=array_column($historyRows,'id');bookingTermsPrefetch($conn,$hid);qrphLatestClaimPrefetch($conn,$hid);foreach($historyRows as $b):
$pstatus=$b['p_status']?:$b['payment_status'];$pmethod=$b['p_method']?:$b['payment_method'];
$canCancel=customerCanCancel($conn,$b)&&$pstatus==='To Pay'&&($b['p_gateway']??'manual')==='manual';
$canPay=paymongoEnabled()&&empty($b['amount_is_estimate'])&&in_array($b['status'],['Pending','Approved'],true)&&in_array($pstatus,['To Pay','Pending Online Payment'],true)&&strtotime($b['booking_date'].' '.$b['booking_time'])>time();
$qrClaim=qrphLatestClaim($conn,(int)$b['id']);
$qrPay=$qrAvailable&&in_array($b['status'],['Pending','Approved'],true)&&$pstatus==='To Pay'&&empty($b['amount_is_estimate'])&&in_array($b['p_gateway'],['manual','qrph_staff'],true);
if($qrAvailable&&$b['p_gateway']!=='paymongo')$canPay=false;
if($qrClaim&&$qrClaim['status']==='submitted')$canCancel=false;
$canPayPal=$paypalOn&&empty($b['amount_is_estimate'])&&in_array($b['status'],['Pending','Approved'],true)&&in_array($pstatus,['To Pay','Pending Online Payment'],true)&&strtotime($b['booking_date'].' '.$b['booking_time'])>time()&&in_array($b['p_gateway']??'manual',['manual','paypal'],true)&&!($qrClaim&&$qrClaim['status']==='submitted');
$terms=bookingTerms($conn,(int)$b['id']);?><tr>
<td data-label="When"><strong><?=h(date('M j, Y',strtotime($b['booking_date'])))?></strong><br><span class="muted"><?=h(date('g:i A',strtotime($b['booking_time'])))?></span></td>
<td data-label="Services"><?=h($b['services']?:$b['service_type'])?><?php if((int)$b['total_duration_minutes']>0):?><br><span class="muted">~<?= (int)$b['total_duration_minutes']?> min</span><?php endif;?></td>
<td data-label="Total"><?=!empty($b['amount_is_estimate'])?'From ':''?>₱<?=number_format((float)$b['amount'],2)?></td>
<td data-label="Appointment"><?=statusPill($b['status'])?><?php if(!empty($b['status_reason'])&&in_array($b['status'],['Rejected','Cancelled'],true)):?><p class="status-reason"><?=h($b['status_reason'])?></p><?php endif;?></td>
<td data-label="Payment"><?php [$pm,$ps]=paymentDisplay((string)$pmethod,(string)$pstatus,$qrClaim,false);?><strong><?=h($pm)?></strong><br><?=statusPill($ps)?><?php if($terms):?><br><small>Initial payment: ₱<?=number_format((int)$terms['deposit_centavos']/100,2)?> · Balance after payment: ₱<?=number_format(max(0,(int)$terms['total_centavos']-(int)$terms['deposit_centavos']-(int)$terms['balance_paid_cents'])/100,2)?></small><?php if($terms['payment_mode']==='test'):?><br><small>Test payment</small><?php endif;?><?php endif;?><?php if($b['reference_number']):?><br><small>Reference: <?=h($b['reference_number'])?></small><?php endif;?></td>
<td class="cell-actions"><div class="action-stack">
<?php if($qrClaim):?><a class="btn secondary small" href="qrph-payment.php?id=<?=(int)$b['id']?>"><?=h($qrClaim['status']==='submitted'?'Waiting for staff verification':'QR Ph payment details')?></a><?php elseif($qrPay):?><a class="btn primary small" href="qrph-payment.php?id=<?=(int)$b['id']?>">Pay online</a><?php endif;?>
<?php if($canPay):?><form method="post" action="backend/create-paymongo-checkout.php" data-payment-confirm><?=csrfInput()?><input type="hidden" name="booking_id" value="<?=(int)$b['id']?>"><button class="btn primary small" type="submit">Pay online</button></form><?php endif;?>
<?php if($canPayPal):?><form method="post" action="backend/create-paypal-order.php" data-payment-confirm><?=csrfInput()?><input type="hidden" name="booking_id" value="<?=(int)$b['id']?>"><button class="btn paypal small" type="submit"><?=($b['p_gateway']??'')==='paypal'?'Continue PayPal payment':'Pay with PayPal / card'?></button></form><?php endif;?>
<?php if($pstatus==='Paid'):?><a class="btn ghost small" href="receipt.php?id=<?=(int)$b['id']?>">Receipt</a><?php endif;?>
<?php if($canCancel):?><form method="post" action="backend/cancel-booking.php" onsubmit="return confirm('Cancel this booking and release the reserved service hours?')"><?=csrfInput()?><input type="hidden" name="booking_id" value="<?=(int)$b['id']?>"><button class="btn danger small" type="submit">Cancel booking</button></form>
<?php elseif(in_array($b['status'],['Pending','Approved','Checked-in'],true)):?><span class="field-help">Cancellation closed. Contact salon staff.</span><?php endif;?>
</div></td></tr><?php endforeach;?></tbody></table></div></div><nav aria-label="Booking history pages" class="button-row"><?php if($page>1):?><a class="btn secondary" href="?<?=h(http_build_query(['q'=>$q,'page'=>$page-1]))?>">Previous</a><?php endif;?><?php if($page<$pages):?><a class="btn secondary" href="?<?=h(http_build_query(['q'=>$q,'page'=>$page+1]))?>">Next</a><?php endif;?></nav></div></main><script src="js/site-ui.js?v=6" defer></script><style>
#paymentConfirmDialog {
    box-sizing: border-box;
    width: min(480px, calc(100vw - 32px));
    max-height: 85vh;
    overflow-y: auto;
    margin: auto;
    padding: 28px;
    border: 1px solid #d7b6bf;
    border-radius: 22px;
    background: #fffafb;
    color: #38272c;
    box-shadow: 0 24px 80px rgba(0,0,0,.25);
}
#paymentConfirmDialog::backdrop {
    background: rgba(30,20,24,.6);
}
#paymentConfirmDialog h2 {
    margin: 0 0 14px;
    color: #914759;
    font-size: 25px;
}
#paymentConfirmDialog p {
    margin: 0 0 24px;
    line-height: 1.7;
    color: #503b42;
}
#paymentConfirmDialog .payment-dialog-actions {
    display: flex;
    justify-content: flex-end;
    flex-wrap: wrap;
    gap: 12px;
}
#paymentConfirmDialog button {
    min-height: 44px;
}
@media (max-width: 480px) {
    #paymentConfirmDialog .payment-dialog-actions button {
        width: 100%;
    }
}
</style>

<dialog id="paymentConfirmDialog"
        aria-labelledby="paymentConfirmTitle"
        aria-describedby="paymentConfirmDescription">
    <h2 id="paymentConfirmTitle">Continue to payment?</h2>

    <p id="paymentConfirmDescription">
        Once paid online, customer-initiated cancellations are normally
        non-refundable, except as required by law.
        You will continue to <span data-pay-provider>PayMongo</span> to complete your payment.
    </p>

    <div class="payment-dialog-actions">
        <button type="button" class="btn secondary" id="paymentGoBack">
            Go Back
        </button>
        <button type="button" class="btn primary" id="paymentContinue">
            Continue to <span data-pay-provider>PayMongo</span>
        </button>
    </div>
</dialog>

<script>
(() => {
    const dialog = document.getElementById('paymentConfirmDialog');
    const back = document.getElementById('paymentGoBack');
    const proceed = document.getElementById('paymentContinue');

    let pendingForm = null;
    let trigger = null;
    let submitting = false;
    let approved = false;

    document.addEventListener('submit', event => {
            const form = event.target.closest('form[data-payment-confirm]');
            if (!form) return;
            if (submitting) {
                event.preventDefault();
                return;
            }

            if (approved && pendingForm === form) {
                approved = false;
                submitting = true;
                proceed.disabled = true;
                back.disabled = true;
                proceed.textContent = 'Opening payment...';
                return;
            }

            event.preventDefault();

            if (dialog.open) return;

            pendingForm = form;
            trigger = event.submitter;
            const provider = form.action.includes('paypal') ? 'PayPal' : 'PayMongo';
            dialog.querySelectorAll('[data-pay-provider]').forEach(n => { n.textContent = provider; });
            dialog.showModal();
            back.focus();
    });

    back.addEventListener('click', () => dialog.close());

    dialog.addEventListener('cancel', event => {
        if (submitting) event.preventDefault();
    });

    dialog.addEventListener('close', () => {
        if (submitting) return;
        pendingForm = null;
        approved = false;
        trigger?.focus();
        trigger = null;
    });

    proceed.addEventListener('click', () => {
        if (!pendingForm || submitting) return;

        if (!pendingForm.reportValidity()) {
            dialog.close();
            return;
        }

        approved = true;
        pendingForm.requestSubmit();
        approved = false;
    });

    window.addEventListener('pageshow', () => {
        submitting = false;
        approved = false;
        proceed.disabled = false;
        back.disabled = false;
        proceed.textContent = 'Continue to PayMongo';
        if (dialog.open) dialog.close();
        pendingForm = null;
    });
})();
</script>
<script src="js/live-search.js" defer></script></body></html>
