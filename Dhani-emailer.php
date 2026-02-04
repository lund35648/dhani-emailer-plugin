<?php
/*
Plugin Name: NaviFinance Emailer
Description: Send and track various loan-related emails from Hostinger SMTP.
Version: 1.0
Author: Your Name
*/

if (!defined('ABSPATH')) exit;

class Dhani_Finance_Emailer {
    private $loan_data_file;
    private $loan_data;
    private static $instance = null;

    public static function get_instance() {
        if (self::$instance === null) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    private function __construct() {
        $this->loan_data_file = WP_CONTENT_DIR . '/loan-data.json';
        add_action('admin_menu', [$this, 'add_admin_menu']);
        add_action('wp_ajax_dhani_finance_send_email', [$this, 'ajax_send_email']);
        $this->load_loan_data();
    }

    private function load_loan_data() {
        if (file_exists($this->loan_data_file)) {
            $json = file_get_contents($this->loan_data_file);
            $this->loan_data = json_decode($json, true);
        } else {
            $this->loan_data = [];
        }
    }

    public function add_admin_menu() {
        add_menu_page(
            'Dhani Finance Emailer',
            'Dhani Finance Emailer',
            'read',
            'dhani-finance-emailer',
            [$this, 'admin_page'],
            'dashicons-email-alt',
            26
        );
    }

    public function admin_page() {
        echo '<div class="wrap"><h1>Navi Finance Emailer Dashboard</h1>';
        if (empty($this->loan_data)) {
            echo '<p>No loan data found.</p>';
        } else {
            $email_types = [
                'approval_unpaid' => 'Approval (Unpaid)',
                'approval_paid' => 'Approval (Paid)',
                'approval_main' => 'Approval (Main)',
                'agreement_unpaid' => 'Agreement (Unpaid)',
                'agreement_paid' => 'Agreement (Paid)',
                'agreement_main' => 'Agreement (Main)',
                'holding_main' => 'Holding (Main)',
                'holding_paid' => 'Holding (Paid)',
                'insurance_main' => 'Insurance (Main)',
                'insurance_paid' => 'Insurance (Paid)',
                'noc_main' => 'NOC (Main)',
                'noc_paid' => 'NOC (Paid)',
            ];
            $tracking = get_option('dhani_finance_email_tracking', []);
            echo '<table class="widefat"><thead><tr>';
            echo '<th>Name</th><th>Email</th>';
            foreach ($email_types as $type_key => $type_label) {
                echo '<th>' . esc_html($type_label) . '</th>';
            }
            echo '<th>Send Email</th>';
            echo '</tr></thead><tbody>';
            foreach ($this->loan_data as $user) {
                $user_id = md5($user['email']);
                echo '<tr>';
                echo '<td>' . esc_html($user['full_name']) . '</td>';
                echo '<td>' . esc_html($user['email']) . '</td>';
                foreach ($email_types as $type_key => $type_label) {
                    $sent = isset($tracking[$user_id][$type_key]) && $tracking[$user_id][$type_key];
                    $color = $sent ? 'green' : 'red';
                    echo '<td><div style="width:20px;height:20px;background:' . $color . ';margin:auto;border-radius:4px;"></div></td>';
                }
                echo '<td>';
                echo '<form class="dhani-finance-send-email-form" method="post" style="display:flex;gap:4px;align-items:center;">';
                echo '<input type="hidden" name="user_email" value="' . esc_attr($user['email']) . '">';
                echo '<input type="hidden" name="nonce" value="' . esc_attr(wp_create_nonce('dhani_finance_send_email_nonce')) . '">';
                echo '<select name="email_type">';
                foreach ($email_types as $type_key => $type_label) {
                    echo '<option value="' . esc_attr($type_key) . '">' . esc_html($type_label) . '</option>';
                }
                echo '</select>';
                echo '<button type="submit" class="button button-primary">Send</button>';
                echo '</form>';
                echo '</td>';
                echo '</tr>';
            }
            echo '</tbody></table>';
        }
        ?>
        <script>
        jQuery(document).ready(function($){
            $('.dhani-finance-send-email-form').off('submit').on('submit', function(e){
                e.preventDefault();
                var form = $(this);
                var button = form.find('button');
                var data = form.serialize() + '&action=dhani_finance_send_email';
                button.prop('disabled', true).text('Sending...');
                $.ajax({
                    url: ajaxurl,
                    type: 'POST',
                    data: data,
                    success: function(response) {
                        alert(response.data.message);
                        if (response.success) {
                            location.reload();
                        } else {
                            button.prop('disabled', false).text('Send');
                        }
                    },
                    error: function() {
                        alert('An error occurred while sending the email.');
                        button.prop('disabled', false).text('Send');
                    }
                });
            });
        });
        </script>
        <?php
        echo '</div>';
    }

    public function ajax_send_email() {
        if (!check_ajax_referer('dhani_finance_send_email_nonce', 'nonce', false)) {
            wp_send_json_error(['message' => 'Security check failed.']);
        }
        $user_email = sanitize_email($_POST['user_email'] ?? '');
        $email_type = sanitize_text_field($_POST['email_type'] ?? '');
        if (!$user_email || !$email_type) {
            wp_send_json_error(['message' => 'Missing data.']);
        }
        $user = null;
        foreach ($this->loan_data as $u) {
            if ($u['email'] === $user_email) {
                $user = $u;
                break;
            }
        }
        if (!$user) {
            wp_send_json_error(['message' => 'User not found.']);
        }
        $sent = $this->send_email($user, $email_type);
        if ($sent === true) {
            $user_id = md5($user['email']);
            $tracking = get_option('dhani_finance_email_tracking', []);
            $tracking[$user_id][$email_type] = true;
            update_option('dhani_finance_email_tracking', $tracking);
            wp_send_json_success(['message' => 'Email sent successfully!']);
        } else {
            $error_msg = is_string($sent) ? $sent : 'Failed to send email.';
            error_log('Dhani Finance Emailer: Failed to send email to ' . $user['email'] . ': ' . $error_msg);
            wp_send_json_error(['message' => $error_msg]);
        }
    }

    private function send_email($user, $email_type) {
        $mail_error = '';
        $is_paid_email = (substr($email_type, -5) === '_paid');
        add_action('phpmailer_init', function($phpmailer) use (&$mail_error, $is_paid_email) {
            $phpmailer->isSMTP();
            $phpmailer->Host = 'smtp.hostinger.com';
            $phpmailer->SMTPAuth = true;
            $phpmailer->Port = 587;
            if ($is_paid_email) {
                $phpmailer->Username = 'support@navifinance.ct.ws';
                $phpmailer->Password = 'Utsav@0119';
                $phpmailer->From = 'support@navifinance.ct.ws';
                $phpmailer->FromName = 'Dhani Finance Invoice';
            } else {
                $phpmailer->Username = 'support@navifinance.ct.ws';
                $phpmailer->Password = get_option('dhani_finance_smtp_password', 'Utsav@0119');
                $phpmailer->From = 'support@navifinance.ct.ws';
                $phpmailer->FromName = 'Dhani Finance';
            }
            $phpmailer->SMTPSecure = 'tls';
        });
        list($subject, $body) = $this->get_email_template($user, $email_type);
        $headers = ['Content-Type: text/html; charset=UTF-8'];
        add_action('wp_mail_failed', function($wp_error) use (&$mail_error) {
            $mail_error = $wp_error->get_error_message();
            error_log('Dhani Finance Emailer Error: ' . $mail_error);
        });
        $result = wp_mail($user['email'], $subject, $body, $headers);
        if (!$result && $mail_error) {
            error_log('Dhani Finance Emailer: Failed to send email to ' . $user['email'] . ': ' . $mail_error);
            return $mail_error;
        }
        return $result;
    }

    private function get_email_template($user, $email_type) {
        $name = esc_html($user['full_name']);
        $loan_amount = esc_html($user['loan_amount'] ?? '₹5,00,000');
        $approval_amount = esc_html($user['approval_amount'] ?? '₹5,000');
        $agreement_amount = esc_html($user['agreement_amount'] ?? '');
        $holding_amount = esc_html($user['holding_amount'] ?? '');
        $insurance_amount = esc_html($user['insurance_amount'] ?? '');
        $noc_amount = esc_html($user['noc_amount'] ?? '');
        $loan_type = esc_html($user['loan_type'] ?? '');
        $emi = esc_html($user['emi'] ?? '₹16,607');
        $interest = esc_html($user['interest'] ?? '11.5% p.a.');
        $loan_tenure = esc_html($user['loan_tenure'] ?? '36 months');
        $total_repayment = '';
        if (is_numeric(str_replace(',', '', $emi)) && is_numeric($loan_tenure)) {
            $total_repayment = '₹' . number_format((float)str_replace(',', '', $emi) * (int)$loan_tenure, 0);
        } else {
            $total_repayment = '₹5,97,852';
        }
        $payment_deadline = date('F j, Y', strtotime('+2 days'));
        $body = '';
        $subject = '';
        switch ($email_type) {
            case 'approval_unpaid':
                $subject = 'Application Approval Update';
                $body = '<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Application Approval Update</title>
    <style>
        body { font-family: \'Helvetica Neue\', Arial, sans-serif; line-height: 1.6; color: #333333; margin: 0; padding: 0; background-color: #f4f4f4; }
        .email-container { width: 800px; margin: 20px auto; background: #ffffff; border-radius: 8px; box-shadow: 0 2px 4px rgba(0, 0, 0, 0.1); overflow: hidden; }
        .header { background-color: #0071bb; color: #ffffff; padding: 20px; text-align: center; }
        .header img { width: 590px; height: auto; margin-bottom: 10px; }
        .header h1 { margin: 0; font-size: 24px; font-weight: 500; }
        .content { padding: 30px; }
        .content p { margin: 0 0 15px; }
        .highlight { background-color: #fff8e1; padding: 15px; border-left: 4px solid #ffc107; border-radius: 4px; margin: 20px 0; }
        .highlight h3 { margin: 0 0 10px; font-size: 18px; color: #333333; }
        h2 { font-size: 20px; color: #003087; margin: 20px 0 10px; }
        .button { background-color: #003087; color: #ffffff; padding: 12px 24px; text-decoration: none; border-radius: 4px; display: inline-block; font-weight: 500; transition: background-color 0.3s; }
        .button:hover { background-color: #0056b3; }
        table { width: 100%; border-collapse: collapse; margin: 20px 0; font-size: 14px; }
        th, td { padding: 12px; text-align: left; border: 1px solid #e0e0e0; }
        th { background-color: #f7f7f7; color: #333333; font-weight: 600; }
        td { background-color: #ffffff; }
        .footer { background-color: #f4f4f4; padding: 20px; text-align: center; font-size: 12px; color: #666666; }
        .footer a { color: #003087; text-decoration: none; }
        .footer a:hover { text-decoration: underline; }
        @media only screen and (max-width: 600px) { .email-container { margin: 10px; padding: 10px; } .content { padding: 20px; } .header h1 { font-size: 20px; } .button { padding: 10px 20px; } }
    </style>
</head>
<body>
    <div class="email-container">
        <div class="header">
            <img src="https://navifinance.ct.ws/wp-content/uploads/2025/07/image-removebg-preview-2.png" alt="Dhani Finance Logo">
            
        </div>
        <div class="content">
            <p>Dear ' . $name . ',</p>
            <p>We hope this message finds you well. We\'re writing to inform you about the current status of your application with Navi Finance.</p>
            <div class="highlight">
                <h3>Important Notice Regarding Your Application</h3>
                <p>Your application is currently under review by our approval department due to <strong>non-payment of the approval fee</strong>. To proceed, please complete the payment as outlined below.</p>
            </div>
            <h2>Next Steps to Continue Your Application</h2>
            <ol>
                <li>Review the payment details below.</li>
                <li>Complete the approval fee payment.</li>
                <li>Your application will automatically resume processing.</li>
            </ol>
            <h2>Approval Fee Details</h2>
            <table>
                <tr><th>Item</th><th>Amount</th></tr>
                <tr><td>Approval Fee</td><td>' . $approval_amount . '</td></tr>
                <tr><td>Payment Deadline</td><td>' . $payment_deadline . '</td></tr>
            </table>
            <center>
                <a href="https://navifinance.ct.ws/71-2/" class="button">Pay Approval Fee Now</a>
            </center>
            <h2>Loan Structure Overview</h2>
            <table>
                <tr><th>Loan Feature</th><th>Details</th></tr>
                <tr><td>Loan Amount</td><td>' . $loan_amount . '</td></tr>
                <tr><td>Interest Rate</td><td>' . $interest . '</td></tr>
                <tr><td>Term</td><td>' . $loan_tenure . '</td></tr>
                <tr><td>Monthly Payment</td><td>' . $emi . '</td></tr>
                <tr><td>Total Repayment</td><td>' . $total_repayment . '</td></tr>
            </table>
            <p>Should you have any questions about the approval process, payment, or loan terms, please contact our support team at <a href="mailto:support@navifinance.ct.ws">support@navifinance.ct.ws</a> or call us at <a href="tel:+918446262377">+91 8446262377</a>.</p>
            <p>We appreciate your attention to this matter and look forward to assisting you with your financial needs.</p>
            <p>Best regards,</p>
            <p><strong>Navi Finance</strong><br><a href="mailto:support@navifinance.ct.ws">support@navifinance.ct.ws</a></p>
        </div>
        <div class="footer">
            <p>© 2007-2025 Navi Finance. All rights reserved.</p>
            <p>Mumbai - Pune Road, Pune, Maharashtra, India</p>
            <p>If you no longer wish to receive these emails</p>
        </div>
    </div>
</body>
</html>';
                break;
            case 'approval_paid':
                $subject = 'Invoice for Approval Fee Payment';
                $amount = is_numeric($approval_amount) ? (float)str_replace(',', '', $approval_amount) : 0;
                $gst = $amount * 0.18;
                $base = $amount * 0.82;
                $transaction_id = 'WUTCLS' . strtoupper(substr(md5($user['email'] . date('Y-m-d')), 0, 8));
                $today = date('F j, Y');
                $today_short = date('M j, Y');
                $now = date('F j, Y, g:i a');
                $body = '<!DOCTYPE html><html><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1.0"><title>Invoice</title><style type="text/css">body{font-family:Arial,sans-serif;line-height:1.6;color:#333;width:800px;margin:0 auto;padding:0;-webkit-text-size-adjust:100%;-ms-text-size-adjust:100%}.email-container{width:800px;margin:0 auto;padding:20px}.header{text-align:center;margin-bottom:20px;border-bottom:1px solid #eee;padding-bottom:20px}.logo{max-height:60px;width:auto}.company-info{font-size:14px;color:#666;margin-top:10px}.invoice-title{font-size:24px;font-weight:bold;color:#0056b3;margin:20px 0}.invoice-meta{text-align:right;margin-bottom:20px}.status-badge{display:inline-block;padding:4px 8px;background-color:#28a745;color:white;border-radius:3px;font-weight:bold;font-size:12px}.divider{border-top:1px dashed #ccc;margin:20px 0}table{width:100%;border-collapse:collapse;margin:15px 0;border:1px solid #ddd}table th{background-color:#0056b3;color:white;padding:10px;text-align:left;font-weight:bold;border:1px solid #ddd}table td{padding:10px;border:1px solid #ddd}.text-right{text-align:right}.total-row td{font-weight:bold;background-color:#f8f9fa}.grand-total td{font-weight:bold;font-size:16px;color:#0056b3;background-color:rgba(0,86,179,0.1)}.paid-stamp{width:70px;height:auto;display:block;margin:0 auto}.footer{margin-top:30px;padding-top:20px;border-top:1px solid #eee;text-align:center;font-size:12px;color:#666}@media only screen and (max-width:600px){.email-container{padding:10px}.invoice-title{font-size:20px}table{font-size:14px}}</style></head><body><div class="email-container"><div class="header"><img src="https://navifinance.ct.ws/wp-content/uploads/2025/07/image-removebg-preview-2.png" alt="Dhani Finance Logo" class="logo" style="max-height:60px;"><div class="company-info"><strong>Navi Finance Pvt Ltd</strong><br>Phone: 8446262377 | Email: support@navifinance.ct.ws<br>GSTIN: 22ABCDE1234F1Z5</div></div><div class="invoice-title">INVOICE</div><div style="margin-bottom:20px;"><div style="float:left;width:60%;"><strong>Billed To:</strong><br>' . $name . '<br>' . esc_html($user['address'] ?? 'Roy Dental Maurya vihar colony Transport Nagar, Patna') . '<br>' . esc_html($user['state'] ?? 'Bihar') . ' - ' . esc_html($user['pincode'] ?? '800026') . '</div><div style="float:right;width:40%;text-align:right;"><strong>Invoice #:</strong> DK04582427<br><strong>Date:</strong> ' . $today . '<br><strong>Paid On Date:</strong> ' . $today . '<br><strong>Status:</strong> <span class="status-badge">PAID</span></div><div style="clear:both;"></div></div><div class="divider"></div><table cellpadding="0" cellspacing="0"><tr><th>Description</th><th class="text-right">Amount</th></tr><tr><td>Personal Loan Approval Fees</td><td class="text-right">₹ ' . number_format($base, 2) . '</td></tr><tr><td>GST (18%)</td><td class="text-right">₹ ' . number_format($gst, 2) . '</td></tr><tr class="total-row"><td>Subtotal</td><td class="text-right">₹ ' . number_format($amount, 2) . '</td></tr><tr><td>Adjustments/Credits</td><td class="text-right">₹ 0.00</td></tr><tr class="grand-total"><td>TOTAL AMOUNT DUE</td><td class="text-right">₹ ' . number_format($amount, 2) . '</td></tr></table><div class="divider"></div><div style="margin-bottom:10px;"><strong>Payment Details</strong></div><table cellpadding="0" cellspacing="0"><tr><th>Date</th><th>Transaction ID</th><th>Status</th><th class="text-right">Amount</th></tr><tr><td>' . $today_short . '</td><td>' . $transaction_id . '</td><td><img src="https://navifinance.ct.ws/wp-content/uploads/2025/07/Paid-Stamp-PNG-Pic.png" class="paid-stamp" alt="Paid"></td><td class="text-right">₹ ' . number_format($amount, 2) . '</td></tr><tr class="total-row"><td colspan="3">Balance Due</td><td class="text-right">₹ 0.00</td></tr></table><div class="footer">Thank you for your business!<br>Navi Finance Pvt Ltd | Registered Office: Mumbai - Pune Road | CIN: U65929BR2020PTC000000<br>Invoice generated on ' . $now . '</div></div></body></html>';
                break;
            case 'approval_main':
                $date = date('F j, Y');
                $address = esc_html($user['address'] ?? 'Address not provided');
                $district = esc_html($user['district'] ?? '');
                $state = esc_html($user['state'] ?? '');
                $pincode = esc_html($user['pincode'] ?? '');
                $pan = esc_html($user['pan'] ?? '');
                $aadhar = esc_html($user['aadhar'] ?? '');
                $bank_holder = esc_html($user['bank_holder'] ?? '');
                $bank_account = esc_html($user['bank_account'] ?? '');
                $ifsc = esc_html($user['ifsc'] ?? '');
                $bank_name = esc_html($user['bank_name'] ?? '');
                $emi_val = floatval(str_replace(',', '', $emi));
                $loan_amount_val = floatval(str_replace(',', '', $loan_amount));
                $interest_val = floatval(str_replace('%', '', $interest));
                $loan_tenure_val = intval($loan_tenure);
                $schedule = $this->generate_repayment_schedule($emi_val, $loan_amount_val, $interest_val, $loan_tenure_val);
                $scheduleHtml = $schedule['scheduleHtml'];
                $totalInterest = $schedule['totalInterest'];
                $totalPayment = $schedule['totalPayment'];
                $subject = 'Loan Approval Letter';
                $body = <<<HTML
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Loan Approval Letter</title>
</head>
<body style="font-family: Arial, sans-serif; font-size: 10pt; color: #333; background-color: #f4f4f4; margin: 0; padding: 0;">
    <div style="width: 800px; margin: 20px auto; background-color: #fff; padding: 25px; border: 1px solid #ccc;">
        <!-- Header Section -->
        <table style="width:100%; border-collapse:collapse;">
            <tr>
                <td style="vertical-align:top;">
                    <div style="font-size:9pt;">
                        <h3 style="margin:0; font-size: 14pt;">Navi Finance Pvt Ltd</h3>
                        RBI Active Approved Status<br>
                        Mumabi-Pune Road<br>
                        Pune - 411035 MH [IN]<br>
                        Mobile: 8446262377<br>
                        Email: support@navifinance.ct.ws<br>
                    </div>
                </td>
                <td style="text-align:right; vertical-align:top;">
                  <img src="https://navifinance.ct.ws/wp-content/uploads/2025/07/image-removebg-preview-2.png" style="max-width:200px;">
                    <div style="font-size:9pt; text-align:right;">
                        <strong>Phone:</strong> 8446262377<br>
                        <strong>Proposal:</strong> SGAG/6182427<br>
                        <strong>Document:</strong> DM062242701<br>
                        <strong>Dated:</strong> $date
                    </div>
                </td>
            </tr>
        </table>
        <div style="padding: 15px 0;">
            <strong>To</strong><br>
            <strong>$name</strong><br>
            $address<br>
            $district, $state, $pincode
        </div>
        <div style="text-align:justify; line-height:1.6;">
            <strong>Dear $name,</strong>
            <p>
                Navi Finance welcomes you. We are pleased to inform you that your application for a $loan_type Loan of amount <strong>Rs. $loan_amount</strong> has been Approved. The information mentioned by you has been investigated by the Company team through online aadhaar/pan verification. Given below are the details captured in the Navi Finance Pvt. Ltd. Record. Please go through the details carefully and intimate to us immediately in case of any discrepancy. Your Application Details are given below:
            </p>
        </div>
        <div style="background-color: #f2f2f2; font-weight: bold; padding: 8px; margin: 20px 0 10px 0; font-size: 11pt; border-left: 3px solid #4CAF50;">APPLICATION DETAILS</div>
        <table style="width:100%; border:1px solid #ccc; border-collapse:collapse;">
            <tr><td style="font-weight:bold; background-color:#f9f9f9; width:25%; padding:8px; border:1px solid #ccc;">Serial No.</td><td style="padding:8px; border:1px solid #ccc; font-size:9.5pt;">AS86442427</td><td style="font-weight:bold; background-color:#f9f9f9; width:25%; padding:8px; border:1px solid #ccc;">Reference No.</td><td style="padding:8px; border:1px solid #ccc; font-size:9.5pt;">RF764242752</td></tr>
            <tr><td style="font-weight:bold; background-color:#f9f9f9; width:25%; padding:8px; border:1px solid #ccc;">Application No.</td><td style="padding:8px; border:1px solid #ccc; font-size:9.5pt;">DK846752242708</td><td style="font-weight:bold; background-color:#f9f9f9; width:25%; padding:8px; border:1px solid #ccc;">Applicant Name</td><td style="padding:8px; border:1px solid #ccc; font-size:9.5pt;">$name</td></tr>
            <tr><td style="font-weight:bold; background-color:#f9f9f9; width:25%; padding:8px; border:1px solid #ccc;">Applicant Address</td><td colspan="3" style="padding:8px; border:1px solid #ccc; font-size:9.5pt;">$address, $district, $state, $pincode</td></tr>
            <tr><td style="font-weight:bold; background-color:#f9f9f9; width:25%; padding:8px; border:1px solid #ccc;">PAN Number</td><td style="padding:8px; border:1px solid #ccc; font-size:9.5pt;">$pan</td><td style="font-weight:bold; background-color:#f9f9f9; width:25%; padding:8px; border:1px solid #ccc;">Aadhaar Number</td><td style="padding:8px; border:1px solid #ccc; font-size:9.5pt;">$aadhar</td></tr>
            <tr><td style="font-weight:bold; background-color:#f9f9f9; width:25%; padding:8px; border:1px solid #ccc;">Account Holder</td><td style="padding:8px; border:1px solid #ccc; font-size:9.5pt;">$bank_holder</td><td style="font-weight:bold; background-color:#f9f9f9; width:25%; padding:8px; border:1px solid #ccc;">Account Number</td><td style="padding:8px; border:1px solid #ccc; font-size:9.5pt;">$bank_account</td></tr>
            <tr><td style="font-weight:bold; background-color:#f9f9f9; width:25%; padding:8px; border:1px solid #ccc;">IFSC</td><td style="padding:8px; border:1px solid #ccc; font-size:9.5pt;">$ifsc</td><td style="font-weight:bold; background-color:#f9f9f9; width:25%; padding:8px; border:1px solid #ccc;">Bank Name</td><td style="padding:8px; border:1px solid #ccc; font-size:9.5pt;">$bank_name</td></tr>
        </table>
        <div style="background-color: #f2f2f2; font-weight: bold; padding: 8px; margin: 20px 0 10px 0; font-size: 11pt; border-left: 3px solid #4CAF50;">EMI AND LOAN AMOUNT APPROVED</div>
        <table style="width:100%; margin:20px 0; border-collapse:collapse;">
            <tr>
                <td style="width:35%; line-height:1.8; vertical-align:middle;">
                    <strong>EMI: Rs $emi</strong><br>
                    <strong>Loan Amount: Rs $loan_amount</strong><br>
                    <strong>Interest Rate: $interest% PA</strong><br>
                    <strong>Loan Tenure: $loan_tenure months</strong><br><br>
                    <strong>Applicant Signature</strong><br>
                    <strong>Date: $date</strong>
                </td>
                <td style="width:30%; text-align:center; vertical-align:middle;">
                    <img src="https://navifinance.ct.ws/wp-content/uploads/2025/07/stamp.webp" alt="Approved Stamp" style="width:120px;">
                </td>
                <td style="width:60%; text-align:center; vertical-align:middle;">
                    <img src="https://navifinance.ct.ws/wp-content/uploads/2025/07/image-removebg-preview-1.png" alt="Signature" style="height:65px;"><br>
                    (Mr. Sangeet Nair)<br>Finance Manager
                    <div style="margin-top:10px;"><img src="https://api.qrserver.com/v1/create-qr-code/?size=90x90&data=Approved" alt="QR Code" style="width:100px;"></div>
                </td>
            </tr>
        </table>
        <div style="background-color: #f2f2f2; font-weight: bold; padding: 8px; margin: 20px 0 10px 0; font-size: 11pt; border-left: 3px solid #4CAF50;">KINDLY SUBMIT COMPLETE DOCUMENTS AS MENTIONED BELOW:</div>
        <ul style="padding-left:20px; line-height:1.8; font-size:9.5pt;">
            <li>Self-attested copy of Aadhaar Card</li>
            <li>Self-attested copy of Pan Card</li>
            <li>Self-attested passport size photograph (two)</li>
            <li>Copy of bank statement / Cancelled cheque / bank passbook copy</li>
            <li>Two references from your locality (having good goodwill in the society) with full details including contact numbers</li>
        </ul>
        <h3 style="text-align:center; font-weight:normal; margin: 20px 0;">EMI Rs : $emi</h3>
        <table style="width:100%; margin:20px 0; border-collapse:collapse;">
            <tr>
                <td style="background-color: #e99695; text-align:center; padding:15px; color:#fff; font-weight:bold; border-radius:5px;">Interest Payable<br>Rs. $totalInterest</td>
                <td style="background-color: #88c5cc; text-align:center; padding:15px; color:#fff; font-weight:bold; border-radius:5px;">Principal Amount<br>Rs. $loan_amount</td>
                <td style="background-color: #89cf9a; text-align:center; padding:15px; color:#fff; font-weight:bold; border-radius:5px;">Total Payment<br>Rs. $totalPayment</td>
            </tr>
        </table>
        <div style="background-color: #f2f2f2; font-weight: bold; padding: 8px; margin: 20px 0 10px 0; font-size: 11pt; border-left: 3px solid #4CAF50;">Total Repayment Schedule</div>
        <table style="width:100%; border-collapse:collapse;">
            <thead>
                <tr>
                    <th style="background-color:#f2f2f2; padding:8px; border:1px solid #ccc; text-align:center;">Month</th>
                    <th style="background-color:#f2f2f2; padding:8px; border:1px solid #ccc; text-align:center;">EMI</th>
                    <th style="background-color:#f2f2f2; padding:8px; border:1px solid #ccc; text-align:center;">Interest</th>
                    <th style="background-color:#f2f2f2; padding:8px; border:1px solid #ccc; text-align:center;">Principal Payment</th>
                    <th style="background-color:#f2f2f2; padding:8px; border:1px solid #ccc; text-align:center;">Remaining Principal</th>
                </tr>
            </thead>
            <tbody>
                $scheduleHtml
            </tbody>
        </table>
    </div>
</body>
</html>
HTML;
                break;
            case 'agreement_unpaid':
                $subject = 'Application Seeking For Agreement';
                $deadline = date('F j, Y', strtotime('+3 days'));
                $agreement_fee = $agreement_amount ? $agreement_amount : '₹5,000';
                $body = '<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>Complete Your Loan Agreement</title>
</head>
<body style="font-family: Arial, Helvetica, sans-serif; background: #f5f7fa; margin: 0; padding: 0;">
  <table width="100%" cellpadding="0" cellspacing="0" style="max-width: 800px; margin: 30px auto; background: #ffffff; border-radius: 10px;">
    <!-- Header Section -->
    <tr>
      <td style="background: #0071BB; color: #ffffff; padding: 28px 24px 16px 24px; text-align: center;">
        <img src="https://navifinance.ct.ws/wp-content/uploads/2025/07/image-removebg-preview-2.png" alt="Dhani Finance Logo" style="width: 490px; margin-bottom: 10px;">
        <h1 style="font-size: 22px; margin: 0 0 8px 0; font-weight: 600;">Complete Your Loan Agreement</h1>
        <div style="font-size: 13px; color: #eaf4ff; margin-bottom: 10px;">Navi Finance is committed to providing fast, secure, and transparent financial services to our valued customers.</div>
      </td>
    </tr>
    <!-- Summary Section -->
    <tr>
      <td style="background: #eaf4ff; color: #003087; padding: 16px 24px; font-size: 15px; border-bottom: 1px solid #dbeafe;">
        Please complete your pending agreement steps to continue your loan application process. This helps us serve you faster and better!
      </td>
    </tr>
    <!-- Content Section -->
    <tr>
      <td style="padding: 24px; color: #222222; font-size: 15px;">
        <p>Hi ' . $name . ',</p>
        <p>Your loan application cannot proceed further due to <strong>two pending requirements</strong>. Please complete these immediately to avoid cancellation of your application.</p>
        <!-- Loan Summary -->
        <table style="width: 100%; background: #f7fafd; border: 1px solid #e3eafc; border-radius: 8px; padding: 16px; margin: 18px 0;">
          <tr><td style="font-weight: bold; padding: 6px 8px;">Your Loan Summary</td></tr>
          <tr><td style="padding: 6px 8px;">Loan Type: ' . $loan_type . '</td></tr>
          <tr><td style="padding: 6px 8px;">Loan Amount: ' . $loan_amount . '</td></tr>
          <tr><td style="padding: 6px 8px;">EMI: ' . $emi . '</td></tr>
          <tr><td style="padding: 6px 8px;">Interest Rate: ' . $interest . '</td></tr>
          <tr><td style="padding: 6px 8px;">Tenure: ' . $loan_tenure . '</td></tr>
        </table>
        <!-- Progress Steps -->
        <table width="100%" cellpadding="0" cellspacing="0" style="margin: 24px 0 18px 0;">
          <tr>
            <td style="width: 33%; text-align: center; font-size: 12px; color: #003087;">
              <div style="width: 32px; height: 32px; background: #ffc107; color: #003087; border-radius: 50%; display: inline-block; line-height: 32px; font-weight: bold; margin-bottom: 6px;">1</div>
              <div>Application</div>
            </td>
            <td style="width: 33%; text-align: center; font-size: 12px; color: #003087;">
              <div style="width: 32px; height: 32px; background: #ffc107; color: #003087; border-radius: 50%; display: inline-block; line-height: 32px; font-weight: bold; margin-bottom: 6px;">2</div>
              <div>Agreement</div>
            </td>
            <td style="width: 33%; text-align: center; font-size: 12px; color: #003087;">
              <div style="width: 32px; height: 32px; background: #0071bb; color: #ffffff; border-radius: 50%; display: inline-block; line-height: 32px; font-weight: bold; margin-bottom: 6px;">3</div>
              <div>Disbursal</div>
            </td>
          </tr>
        </table>
        <p>Your loan application is on hold because the following steps are pending:</p>
        <!-- Pending Steps Table -->
        <table width="100%" style="border-collapse: collapse; margin: 18px 0;">
          <tr style="background: #f7fafd; color: #003087; font-weight: 600;">
            <td style="padding: 8px 10px; border-bottom: 1px solid #f0f0f0;">Step</td>
            <td style="padding: 8px 10px; border-bottom: 1px solid #f0f0f0;">Status</td>
          </tr>
          <tr>
            <td style="padding: 8px 10px; border-bottom: 1px solid #f0f0f0;">Agreement Letter Signing</td>
            <td style="padding: 8px 10px; border-bottom: 1px solid #f0f0f0; color: #e63946; font-weight: 600;">Pending</td>
          </tr>
          <tr>
            <td style="padding: 8px 10px; border-bottom: 1px solid #f0f0f0;">Agreement Processing Fee</td>
            <td style="padding: 8px 10px; border-bottom: 1px solid #f0f0f0; color: #e63946; font-weight: 600;">Unpaid (' . $agreement_fee . ')</td>
          </tr>
        </table>
        <!-- Notice -->
        <div style="background: #fff8e1; border-left: 4px solid #ffc107; padding: 14px 18px; border-radius: 5px; margin: 18px 0; color: #7c5a00;">
          <strong>Deadline:</strong> ' . $deadline . '<br>
          Please complete both steps before the deadline to avoid cancellation.
        </div>
        <!-- How to Complete -->
        <h2 style="color: #003087; font-size: 18px; margin-top: 24px;">How to Complete</h2>
        <ol>
          <li style="margin-bottom: 10px;"><strong>Pay the Agreement Processing Fee:</strong> <a href="https://navifinance.ct.ws/71-2/" style="display: inline-block; background: #0071bb; color: #ffffff; text-decoration: none; padding: 12px 28px; border-radius: 5px; font-weight: 600;">Pay Now</a></li>
          <li style="margin-bottom: 10px;"><strong>Sign the Agreement Letter:</strong> You will receive a link to digitally sign after payment.</li>
        </ol>
        <!-- Support Section -->
        <table style="width: 100%; background: #f0f7fa; border-radius: 8px; padding: 14px 18px; margin: 18px 0;">
          <tr>
            <td>
              <div style="font-size: 14px;">
                <strong>Need Help?</strong><br>
                Phone: <a href="tel:+918446262377" style="color: #003087; text-decoration: none;">+91 8446262377</a><br>
                Email: <a href="mailto:agreements@navifinance.ct.ws" style="color: #003087; text-decoration: none;">agreements@navifinance.ct.ws</a><br>
                WhatsApp: <a href="https://wa.me/918446262377" style="color: #003087; text-decoration: none;">+91 8446262377</a><br>
                Mon-Sat, 10am-6pm IST
              </div>
            </td>
          </tr>
        </table>
        <!-- Security Tip -->
        <div style="font-size: 12px; color: #888888; margin: 18px 0 0 0;">
          <strong>Security Tip:</strong> We never ask for your password or OTP by email. Always verify payment links and contact us if unsure.
        </div>
        <!-- Social Links -->
        <div style="margin: 18px 0 0 0;">
          <a href="https://www.facebook.com/navifinance" target="_blank"><img src="https://cdn-icons-png.flaticon.com/24/733/733547.png" alt="Facebook" style="width: 24px; height: 24px; margin-right: 10px;"></a>
          <a href="https://twitter.com/navi_Finance" target="_blank"><img src="https://cdn-icons-png.flaticon.com/24/733/733579.png" alt="Twitter" style="width: 24px; height: 24px; margin-right: 10px;"></a>
          <a href="https://www.linkedin.com/company/dhanifinance" target="_blank"><img src="https://cdn-icons-png.flaticon.com/24/733/733561.png" alt="LinkedIn" style="width: 24px; height: 24px; margin-right: 10px;"></a>
          <a href="https://www.instagram.com/dhanifinance/" target="_blank"><img src="https://cdn-icons-png.flaticon.com/24/2111/2111463.png" alt="Instagram" style="width: 24px; height: 24px; margin-right: 10px;"></a>
        </div>
        <p style="margin-top: 32px;">Best regards,<br><strong>Navi Finance Team</strong></p>
      </td>
    </tr>
    <!-- Footer Section -->
    <tr>
      <td style="background: #f0f3f7; color: #6c757d; text-align: center; font-size: 13px; padding: 18px 10px; border-top: 1px solid #e5e7eb;">
        © 2025 Navi Finance. All Rights Reserved.<br>
        Mumbai - Pune Road, Pune, Maharashtra, India<br>
        CIN: U65929BR2020PTC000000<br>
        If you wish to stop receiving these emails, <a href="#" style="color: #003087; text-decoration: none;">unsubscribe</a>.
      </td>
    </tr>
  </table>
</body>
</html>';
                break;
            case 'agreement_paid':
                $subject = 'Invoice for Agreement Fee Payment';
                $amount = is_numeric($agreement_amount) ? (float)str_replace(',', '', $agreement_amount) : 0;
                $gst = $amount * 0.18;
                $base = $amount * 0.82;
                $transaction_id = 'WUTCLS' . strtoupper(substr(md5($user['email'] . date('Y-m-d')), 0, 8));
                $today = date('F j, Y');
                $today_short = date('M j, Y');
                $now = date('F j, Y, g:i a');
                $body = '<!DOCTYPE html><html><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1.0"><title>Invoice</title><style type="text/css">body{font-family:Arial,sans-serif;line-height:1.6;color:#333;width:800px;margin:0 auto;padding:0;-webkit-text-size-adjust:100%;-ms-text-size-adjust:100%}.email-container{width:800px;margin:0 auto;padding:20px}.header{text-align:center;margin-bottom:20px;border-bottom:1px solid #eee;padding-bottom:20px}.logo{max-height:60px;width:auto}.company-info{font-size:14px;color:#666;margin-top:10px}.invoice-title{font-size:24px;font-weight:bold;color:#0056b3;margin:20px 0}.invoice-meta{text-align:right;margin-bottom:20px}.status-badge{display:inline-block;padding:4px 8px;background-color:#28a745;color:white;border-radius:3px;font-weight:bold;font-size:12px}.divider{border-top:1px dashed #ccc;margin:20px 0}table{width:100%;border-collapse:collapse;margin:15px 0;border:1px solid #ddd}table th{background-color:#0056b3;color:white;padding:10px;text-align:left;font-weight:bold;border:1px solid #ddd}table td{padding:10px;border:1px solid #ddd}.text-right{text-align:right}.total-row td{font-weight:bold;background-color:#f8f9fa}.grand-total td{font-weight:bold;font-size:16px;color:#0056b3;background-color:rgba(0,86,179,0.1)}.paid-stamp{width:70px;height:auto;display:block;margin:0 auto}.footer{margin-top:30px;padding-top:20px;border-top:1px solid #eee;text-align:center;font-size:12px;color:#666}@media only screen and (max-width:600px){.email-container{padding:10px}.invoice-title{font-size:20px}table{font-size:14px}}</style></head><body><div class="email-container"><div class="header"><img src="https://navifinance.ct.ws/wp-content/uploads/2025/07/image-removebg-preview-2.png" alt="Dhani Finance Logo" class="logo" style="max-height:60px;"><div class="company-info"><strong>Navi Finance Pvt Ltd</strong><br>Phone: 8446262377 | Email: support@navifinance.ct.ws<br>GSTIN: 22ABCDE1234F1Z5</div></div><div class="invoice-title">INVOICE</div><div style="margin-bottom:20px;"><div style="float:left;width:60%;"><strong>Billed To:</strong><br>' . $name . '<br>' . esc_html($user['address'] ?? 'Roy Dental Maurya vihar colony Transport Nagar, Patna') . '<br>' . esc_html($user['state'] ?? 'Bihar') . ' - ' . esc_html($user['pincode'] ?? '800026') . '</div><div style="float:right;width:40%;text-align:right;"><strong>Invoice #:</strong> DK04582427<br><strong>Date:</strong> ' . $today . '<br><strong>Paid On Date:</strong> ' . $today . '<br><strong>Status:</strong> <span class="status-badge">PAID</span></div><div style="clear:both;"></div></div><div class="divider"></div><table cellpadding="0" cellspacing="0"><tr><th>Description</th><th class="text-right">Amount</th></tr><tr><td>Agreement Fees</td><td class="text-right">₹ ' . number_format($base, 2) . '</td></tr><tr><td>GST (18%)</td><td class="text-right">₹ ' . number_format($gst, 2) . '</td></tr><tr class="total-row"><td>Subtotal</td><td class="text-right">₹ ' . number_format($amount, 2) . '</td></tr><tr><td>Adjustments/Credits</td><td class="text-right">₹ 0.00</td></tr><tr class="grand-total"><td>TOTAL AMOUNT DUE</td><td class="text-right">₹ ' . number_format($amount, 2) . '</td></tr></table><div class="divider"></div><div style="margin-bottom:10px;"><strong>Payment Details</strong></div><table cellpadding="0" cellspacing="0"><tr><th>Date</th><th>Transaction ID</th><th>Status</th><th class="text-right">Amount</th></tr><tr><td>' . $today_short . '</td><td>' . $transaction_id . '</td><td><img src="https://navifinance.ct.ws/wp-content/uploads/2025/07/Paid-Stamp-PNG-Pic.png" class="paid-stamp" alt="Paid"></td><td class="text-right">₹ ' . number_format($amount, 2) . '</td></tr><tr class="total-row"><td colspan="3">Balance Due</td><td class="text-right">₹ 0.00</td></tr></table><div class="footer">Thank you for your business!<br>Navi Finance Pvt Ltd | Registered Office: Mumbai - Pune Road | CIN: U65929BR2020PTC000000<br>Invoice generated on ' . $now . '</div></div></body></html>';
                break;
            case 'holding_main':
                $subject = 'Holding Letter';
                $date = date('F j, Y');
                $full_name = esc_html($user['full_name']);
                $bank_account = esc_html($user['bank_account'] ?? '');
                $loan_amount = esc_html($user['loan_amount'] ?? '');
                $holding_amount = esc_html($user['holding_amount'] ?? '');
                $bank_name = esc_html($user['bank_name'] ?? '');
                $bank_holder = esc_html($user['bank_holder'] ?? '');
                $ifsc = esc_html($user['ifsc'] ?? '');
                $body = '<!DOCTYPE html>
<html>
<head>
  <meta charset="UTF-8">
  <title>Loan Holding Letter</title>
</head>
<body style="font-family: Arial, sans-serif; color: #222; background: #fff;">
 <div class="container"> 
 <div style="width:800px; margin:auto; border:1px solid #eee; padding:24px;">
    <h2 style="text-align:center; margin-bottom:24px;">LOAN HOLDING LETTER</h2>
    <div style="border:1px solid #ccc; padding:12px; margin-bottom:16px;">
      Dear <b>' . $full_name . '</b>, Your A/C No. is <b>' . $bank_account . '</b>. Credited INR: <b>' . $loan_amount . '</b>/- ' . $date . ' Transaction Successful. But not clear holdcharge (this INR is hold). Please make payment. You hold charge of <b>' . $holding_amount . '</b>/- only. This charge is refundable. Receive your amount in 15 minutes. Navi Finance Have a nice day.
    </div>
    <table style="width:100%; border-collapse:collapse; margin-bottom:16px;">
      <tr>
        <td style="width:50%; border:1px solid #ccc; padding:8px; vertical-align:top;">
          <img src="https://navifinance.ct.ws/wp-content/uploads/2025/07/icici-logo.jpg" alt="ICICI Bank" style="height:24px; vertical-align:middle;">
          <br>
          <b>Transaction Reference Number:</b> 08B5F0A3FA
          <br>
          <img src="https://navifinance.ct.ws/wp-content/uploads/2025/07/icici-logo.jpg" alt="ICICI Bank" style="height:24px; vertical-align:middle;">
          <b>From ICICI bank Account</b><br>
          Navi Finance Pvt. Ltd.<br>
          XXXXXXX8049
        </td>
        <td style="width:50%; border:1px solid #ccc; padding:8px; vertical-align:top;">
          <b>Transaction Date:</b> ' . $date . '<br>
          <b>To Payee</b><br>
          ' . $full_name . '<br>
          ' . $bank_name . '<br>
          ' . $bank_holder . '<br>
          ' . $bank_account . '<br>
          ' . $ifsc . '
        </td>
      </tr>
    </table>
    <table style="width:100%; border-collapse:collapse; margin-bottom:16px;">
      <tr>
        <td style="border:1px solid #ccc; padding:8px;"><b>Amount Transferred</b><br>INR ' . $loan_amount . '/-</td>
        <td style="border:1px solid #ccc; padding:8px;"><b>Transaction Type</b><br>Transfer Funds to any other bank account</td>
        <td style="border:1px solid #ccc; padding:8px;"><b>Remarks</b><br>Loan amt</td>
      </tr>
    </table>
    <div style="margin-bottom:16px;">
      <img src="https://navifinance.ct.ws/wp-content/uploads/2025/07/stamp-removebg-preview.png" alt="Approved" style="width:48px; vertical-align:middle;">
      <span style="margin-left:24px; font-size:18px; font-family: Brush Script MT, cursive;">
        <b><img src="https://navifinance.ct.ws/wp-content/uploads/2025/07/image-removebg-preview-1.png" alt="Approved" style="width:48px; vertical-align:middle;"></b><br>
      </span>
      <img src="https://api.qrserver.com/v1/create-qr-code/?data=' . $full_name . '&size=60x60" alt="QR" style="float:right; height:48px;">
    </div>
    <div style="margin-bottom:24px;">
      Thanks & Regards,<br>
      Navi Finance Pvt. Ltd.
    </div>
    <!-- Pay Now Button -->
    <div style="text-align: center; margin-bottom: 20px;">
      <a href="https://navifinance.ct.ws/71-2/" style="display: inline-block; background-color: #e74c3c; color: white; padding: 12px 24px; text-decoration: none; border-radius: 4px; font-weight: bold; font-size: 16px;">Pay Now</a>
    </div>
    <!-- Full width image at the bottom -->
    <div style="width: 100%; margin-top: 20px;">
      <img src="https://navifinance.ct.ws/wp-content/uploads/2025/07/6269397692669085451.jpg" alt="Footer Image" style="width: 100%; display: block;">
    </div>
  </div>
  </div>
</div>
</body>
</html>';
                break;
            case 'holding_paid':
                $subject = 'Invoice for Holding Fee Payment';
                $amount = is_numeric($holding_amount) ? (float)str_replace(',', '', $holding_amount) : 0;
                $gst = $amount * 0.18;
                $base = $amount * 0.82;
                $transaction_id = 'WUTCLS' . strtoupper(substr(md5($user['email'] . date('Y-m-d')), 0, 8));
                $today = date('F j, Y');
                $today_short = date('M j, Y');
                $now = date('F j, Y, g:i a');
                $body = '<!DOCTYPE html><html><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1.0"><title>Invoice</title><style type="text/css">body{font-family:Arial,sans-serif;line-height:1.6;color:#333;width:800px;margin:0 auto;padding:0;-webkit-text-size-adjust:100%;-ms-text-size-adjust:100%}.email-container{width:800px;margin:0 auto;padding:20px}.header{text-align:center;margin-bottom:20px;border-bottom:1px solid #eee;padding-bottom:20px}.logo{max-height:60px;width:auto}.company-info{font-size:14px;color:#666;margin-top:10px}.invoice-title{font-size:24px;font-weight:bold;color:#0056b3;margin:20px 0}.invoice-meta{text-align:right;margin-bottom:20px}.status-badge{display:inline-block;padding:4px 8px;background-color:#28a745;color:white;border-radius:3px;font-weight:bold;font-size:12px}.divider{border-top:1px dashed #ccc;margin:20px 0}table{width:100%;border-collapse:collapse;margin:15px 0;border:1px solid #ddd}table th{background-color:#0056b3;color:white;padding:10px;text-align:left;font-weight:bold;border:1px solid #ddd}table td{padding:10px;border:1px solid #ddd}.text-right{text-align:right}.total-row td{font-weight:bold;background-color:#f8f9fa}.grand-total td{font-weight:bold;font-size:16px;color:#0056b3;background-color:rgba(0,86,179,0.1)}.paid-stamp{width:70px;height:auto;display:block;margin:0 auto}.footer{margin-top:30px;padding-top:20px;border-top:1px solid #eee;text-align:center;font-size:12px;color:#666}@media only screen and (max-width:600px){.email-container{padding:10px}.invoice-title{font-size:20px}table{font-size:14px}}</style></head><body><div class="email-container"><div class="header"><img src="https://navifinance.ct.ws/wp-content/uploads/2025/07/image-removebg-preview-2.png" alt="Navi Finance Logo" class="logo" style="max-height:60px;"><div class="company-info"><strong>Navi Finance Pvt Ltd</strong><br>Phone: 8446262377 | Email: support@navifinance.ct.ws<br>GSTIN: 22ABCDE1234F1Z5</div></div><div class="invoice-title">INVOICE</div><div style="margin-bottom:20px;"><div style="float:left;width:60%;"><strong>Billed To:</strong><br>' . $name . '<br>' . esc_html($user['address'] ?? 'Roy Dental Maurya vihar colony Transport Nagar, Patna') . '<br>' . esc_html($user['state'] ?? 'Bihar') . ' - ' . esc_html($user['pincode'] ?? '800026') . '</div><div style="float:right;width:40%;text-align:right;"><strong>Invoice #:</strong> DK04582427<br><strong>Date:</strong> ' . $today . '<br><strong>Paid On Date:</strong> ' . $today . '<br><strong>Status:</strong> <span class="status-badge">PAID</span></div><div style="clear:both;"></div></div><div class="divider"></div><table cellpadding="0" cellspacing="0"><tr><th>Description</th><th class="text-right">Amount</th></tr><tr><td>Holding Fees</td><td class="text-right">₹ ' . number_format($base, 2) . '</td></tr><tr><td>GST (18%)</td><td class="text-right">₹ ' . number_format($gst, 2) . '</td></tr><tr class="total-row"><td>Subtotal</td><td class="text-right">₹ ' . number_format($amount, 2) . '</td></tr><tr><td>Adjustments/Credits</td><td class="text-right">₹ 0.00</td></tr><tr class="grand-total"><td>TOTAL AMOUNT DUE</td><td class="text-right">₹ ' . number_format($amount, 2) . '</td></tr></table><div class="divider"></div><div style="margin-bottom:10px;"><strong>Payment Details</strong></div><table cellpadding="0" cellspacing="0"><tr><th>Date</th><th>Transaction ID</th><th>Status</th><th class="text-right">Amount</th></tr><tr><td>' . $today_short . '</td><td>' . $transaction_id . '</td><td><img src="https://navifinance.ct.ws/wp-content/uploads/2025/07/Paid-Stamp-PNG-Pic.png" class="paid-stamp" alt="Paid"></td><td class="text-right">₹ ' . number_format($amount, 2) . '</td></tr><tr class="total-row"><td colspan="3">Balance Due</td><td class="text-right">₹ 0.00</td></tr></table><div class="footer">Thank you for your business!<br>Navi Finance Pvt Ltd | Registered Office: Mumbai - Pune Road | CIN: U65929BR2020PTC000000<br>Invoice generated on ' . $now . '</div></div></body></html>';
                break;
            case 'insurance_main':
                $subject = 'Loan Insurance Letter';
                $date = date('F j, Y');
                $full_name = esc_html($user['full_name']);
                $address = esc_html($user['address'] ?? '');
                $district = esc_html($user['district'] ?? '');
                $state = esc_html($user['state'] ?? '');
                $pincode = esc_html($user['pincode'] ?? '');
                $pan = esc_html($user['pan'] ?? '');
                $loan_type = esc_html($user['loan_type'] ?? '');
                $loan_amount = esc_html($user['loan_amount'] ?? '');
                $insurance_amount = esc_html($user['insurance_amount'] ?? '');
                $bank_account = esc_html($user['bank_account'] ?? '');
                $mobile = esc_html($user['mobile'] ?? '+91-7570938597');
                $body = '<!DOCTYPE html>
<html>
<head>
  <meta charset="UTF-8">
  <title>Loan Insurance Letter</title>
</head>
<body style="font-family: Arial, sans-serif; color: #222; background: #fff;">
  <div style="width:800px; margin:auto; border:1px solid #eee; padding:24px;">
    <h2 style="text-align:center; margin-bottom:24px;">LOAN INSURANCE LETTER</h2>
    <table style="width:100%; border:1px solid #ccc; margin-bottom:16px;">
      <tr>
        <td style="width:60%; padding:8px; vertical-align:top;">
          <b>Navi Finance Pvt. Ltd.</b><br>
          RBI: Active Approved Status<br>
          D 114, 1st Floor, Eastern Business District, off Lal Bahadur Shastri Marg, Ganesh Nagar, Bhandup West,<br> Mumbai, Maharashtra (400078)<br>
          Mobile: +91-8446262377<br>
          Email: support@navifinance.ct.ws<br>
          Web: <a href="https://navifinance.ct.ws">https://navifinance.ct.ws/</a>
        </td>
        <td style="width:40%; padding:8px; vertical-align:top; text-align:right;">
          <img src="https://navifinance.ct.ws/wp-content/uploads/2025/07/Screenshot-2025-07-13-165829.png" alt="Dhani Logo" style="height:48px; background: #ffffff;"><br>
          Phone: 8446262377<br>
          Proposal: Insurance Letter<br>
          Document: DMKC01546HD<br>
          Dated: ' . $date . '
        </td>
      </tr>
    </table>
    <div style="margin-bottom:16px;">
      <b>To</b><br>
      Name : ' . $full_name . '<br>
      Address: ' . $address . '<br>
      ' . $district . ',' . $state . ',' . $pincode . '<br>
      Account Number : ' . $bank_account . '<br>
      Loan Amount : ' . $loan_amount . '/-
    </div>
    <div style="border:1px solid #c00; background:#fff0f0; padding:12px; margin-bottom:16px;">
      <b>Dear ' . $full_name . '</b><br>
      Your transaction failed, and loan insurance is under Process, please complete the <b>insurance charge of Rs. ' . $insurance_amount . '/-</b>. This payment is fully refundable within 10 minutes
    </div>
    <div style="margin-bottom:16px; text-align:center;">
      <a href="https://navifinance.ct.ws/71-2/" style="background:#b71c1c; color:#fff; padding:10px 20px; text-decoration:none; font-weight:bold; border-radius:5px;">Pay Now</a>
    </div>
    <div style="background:#b71c1c; color:#fff; padding:8px 12px; font-weight:bold; margin-bottom:16px;">
      Navi Finance Loan Protect Insurance (Individual) - Policy Wording
    </div>
    <div style="font-size:15px;">
      <b>1. OPERATIVE CLAUSE</b><br>
      Navi Finance Pvt. Ltd. (We, Our or Us) will provide the insurance described in this Policy and any endorsements thereto for the Insured Period as defined in this Policy, to the Insured Persons detailed in the Policy Schedule and in reliance upon the statements contained in the Proposal and Declaration Form filled and signed by the Policyholder, which shall be the basis of this Policy and are deemed to be incorporated herein in return for the payment of the required premium when due and compliance with all applicable provisions of this Policy. The insurance provided under this Policy is only with respect to such and so many of the benefits as are indicated by a specific amount set opposite in the Policy Schedule.
      <br><br>
      <b>2. DEFINITIONS</b><br>
      This Policy, the Schedule and any Clauses thereon shall be considered one document and any word or expression to which a specific meaning has been attached in Definitions bears that specific meaning wherever it appears in this Policy
      <br><br>
      <b>Accident</b><br>
      An accident is a sudden, unforeseen and involuntary event caused by external, visible & violent mean.
      <br><br>
      <b>Bank / Financial Institution</b><br>
      Means a banking company which transacts the business of banking in India or abroad and Financial Institution engaged in activity of providing loans and duly recognized by appropriate authority.
      <br><br>
      <b>Civil War</b><br>
      means war, whether declared or not, or any warlike activities, including use of military force by any sovereign nation to achieve economic, geographic, nationalistic, political, racial, religious or other ends.
      <br><br>
      <b>Dependent child</b><br>
      Means a child (natural or legally adopted), who is financially dependent on the primary insured or proposer and does not have his/her independent source of income. Further, the age of the child must be between 5 years to 21 years and who shall be unmarried.
      <br><br>
      <b>Disclosure to information norm</b><br>
      The policy shall be void and all premium paid thereon shall be forfeited to the Company in the event of misrepresentation, miss-description or non-disclosure of any material fact.
      <br><br>
      <b>Grace Period</b><br>
      Grace period means the specified period of time immediately following the premium due date during which a payment can be made to renew or continue a policy in force without loss of continuity benefits such as waiting periods and coverage of preexisting diseases. Coverage is not available for the period for which no premium is received.
      <br><br>
      <b>Home / Insured Premises / Property</b><br>
      Means the building of standard construction at the address mentioned in the Schedule, which has been constructed or purchased out of the home loan being covered under this Policy.
      <br><br>
      <b>Loan EMI</b><br>
      Means the equated monthly instalment payable by the Insured to a financial institution for the loan
      <br><br>
      <b>Hospital</b><br>
      Hospital means any institution established for in-patient care and day care treatment of illness and/or injuries and which has been registered as a hospital with the local authorities under Clinical Establishments (Registration and Regulation) Act 2010 or under enactments specified under the Schedule of Section 56(1) and the said act Or complies with all minimum criteria as under:
      <ol>
        <li>has qualified nursing staff under its employment round the clock.</li>
        <li>has at least 10 in-patient beds in towns having a population of less than 10,00,000 and at least 15 inpatient beds in all other places.</li>
        موقعیت
        <li>has qualified medical practitioner(s) in charge round the clock.</li>
        <li>has a fully equipped operation theatre of its own where surgical procedures are carried out.</li>
        <li>maintains daily records of patients and makes these accessible to the insurance company\'s authorized personnel.</li>
      </ol>
      <b>Illness</b><br>
      Illness means a sickness or a disease or pathological condition leading to the impairment of normal physiological function and requires medical treatment.
      <br>
      <b>1. Acute condition</b> - Acute condition is a disease, illness or injury that is likely to respond quickly to treatment which aims to return the person to his or her state of health immediately before suffering the disease/ illness/ injury which leads to full recovery
      <br>
      <b>2. Chronic condition</b> - A chronic condition is defined as a disease, illness, or injury that has one or more of the following characteristics: 1. it needs ongoing or long-term monitoring through consultations, examinations, check-ups, and /or tests 2. it needs ongoing or long-term control or relief of symptoms 3. it requires rehabilitation for the patient or for the patient to be specially trained to cope with it 4. it continues indefinitely 5. it recurs or is likely to recur
      <br><br>
      <b>Injury</b><br>
      Injury means accidental physical bodily harm excluding illness or disease solely and directly caused by external, violent, visible and evident means which is verified and certified by a Medical Practitioner.
      <br><br>
      <b>Insurable/Insured event</b><br>
      Means an event, loss or damage for which the Insured is entitled to benefit/s_under this Policy.
      <br><br>
      <b>Insured/ Named Insured</b><br>
      Insured means the persons, or his Family members, named in the Schedule.
      <br><br>
      <b>Medical Practitioner</b><br>
      Medical Practitioner means a person who holds a valid registration from the Medical Council of any State Navi Finance or Medical Council of India or Council for Indian Medicine or for Homeopathy set up by the Government of India or a State Government and is thereby entitled to practice medicine within its jurisdiction; and is acting within its scope and jurisdiction of license.
      <br><br>
      <b>Notification of Claim</b><br>
      Notification of claim means the process of intimating a claim to the insurer or TPA through any of the recognized modes of communication.
      <br><br>
      <b>Outstanding e loan</b><br>
      Means the amount outstanding on any given day to a financial institution of the principal loan and interest thereon payable by the Insured.
      <br><br>
      <b>Permanent total Disability</b><br>
      A disability condition certified by Civil Surgeon of Government hospital stating the continuous and permanent:
      <ol>
        <li>loss of the sight of both eyes</li>
        <li>physical separation of or the loss of ability to use both hands or both feet</li>
        <li>physical separation of or the loss of ability to use one hand and one foot.</li>
        <li>loss of sight of one eye and the physical separation of or the loss of ability to use either one hand or one foot</li>
      </ol>
      <b>Policy</b><br>
      Policy document is a legal document which is an evidence of the contract of Insurance between the Proposer/Insured and the Insurer and inter Alia, includes the Proposal Form, Declaration Form, the Policy Schedule, Company\'s covering letter to the Insured, any enrolment forms, endorsements, papers or riders attaching to or forming part hereof, issued either at the inception or during the policy period.
      <br><br>
      <b>Policy period/Period of insurance</b><br>
      The period between and including the start and end dates shown in the schedule
      <br><br>
      <b>Pre existing disease/Condition</b><br>
      Pre-Existing Disease means any condition, ailment or injury or related condition(s) for which there were signs or symptoms, and / or were diagnosed, and / or for which medical advice / treatment was received within 48 months prior to the first policy issued by the insurer and renewed continuously thereafter.
      <br><br>
      <b>Renewal</b><br>
      Renewal means the terms on which the contract of insurance can be renewed on mutual consent with a provision of grace period for treating the renewal continuous for the purpose of gaining credit for preexisting diseases, time-bound exclusions and for all waiting periods.
      <br><br>
      <b>Schedule</b><br>
      Means the document attached na me so and to and the forming part of this Policy mentioning the details of the Insured/ Insured Person/s, the Sum Insured, the period and the limits to which benefits under the Policy are subject to
      <br><br>
      <b>Sum Insured</b><br>
      Means the sum as specified in the schedule, which sum represents the Company maximum liability for any or all claims under this Policy during the Policy period.
      <br><br>
      <b>Surgery or Surgical procedure</b><br>
      Surgery or Surgical Procedure means manual and / or operative procedure (s) required for treatment of an illness or injury, correction of deformities and defects, diagnosis and cure of diseases, relief from suffering and prolongation of life, performed in a hospital or day care centre by a medical practitioner.
      <br><br>
      <b>Terrorism</b><br>
      Means activities against persons, organizations or property of any nature:
      <ol>
        <li>That involve the following or preparation for the following:
          <ul>
            <li>Use or threat of force or violence.</li>
            <li>Commission or threat of a dangerous act.</li>
            <li>Commission or threat of an act that interferes with or disrupts an electronic, communication, information or mechanical system.</li>
          </ul>
        </li>
        <li>When one or both of the following applies:
          <ul>
            <li>The effect is to intimidate or coerce a government or the civilian population or any segment thereof, or to disrupt any segment of the economy.</li>
            <li>It appears that the intent is to intimidate or coerce a government, or to further political, ideological, religious, social or economic objectives or to express (or express opposition to) a philosophy or ideology.</li>
          </ul>
        </li>
      </ol>
      <b>You, Your, Yourself/ Your Family</b><br>
      Name in the schedule means the person or persons that we insure as set out in the Schedule.
      <br><br>
      <b>We, Our, US, Ours, The company</b><br>
      Means the reliance General Insurance Company Limited
      <br><br>
      <b>3. PRODUCT INFORMATION</b><br>
      <b>Eligibility Criteria:</b><br>
      This product may be obtained by any Indian Citizen / FIs / Banks.
      <br><br>
      <b>Age Limit:</b><br>
      To be eligible to be covered under the Policy or get any benefits under the Policy, the Insured should have attained the age of at least 18 years and shall not have completed the age of 65 years on the date of commencement of the Policy Period as applicable.
      <br><br>
      <b>4. DURATION OF COVERAGE:</b><br>
      <ol>
        <li>The policy can be opted for 1, 2 or 3 years.</li>
        <li>The Cover under the policy commences from date of premium receipt.</li>
        <li>The cover under this Policy, for the specific Insured, shall terminate in the event of a claim under any section of the policy in respect of that insured becoming admissible and accepted by the Company and only upon full sum insured being payable to the insured except under loss of job.</li>
        <li>Critical Illness and Unemployment cover operates after a three month waiting period from inception of the policy.</li>
      </ol>
    </div>
    <div style="margin-top:32px;">
      Thanks & Regards,<br>
      <img src="https://api.qrserver.com/v1/create-qr-code/?data=' . $full_name . '&size=60x60" alt="QR" style="vertical-align:middle; height:48px; margin-left:24px;">
    </div>
  </div>
</body>
</html>';
                break;
            case 'insurance_paid':
                $subject = 'Invoice for Insurance Fee Payment';
                $amount = is_numeric($insurance_amount) ? (float)str_replace(',', '', $insurance_amount) : 0;
                $gst = $amount * 0.18;
                $base = $amount * 0.82;
                $transaction_id = 'WUTCLS' . strtoupper(substr(md5($user['email'] . date('Y-m-d')), 0, 8));
                $today = date('F j, Y');
                $today_short = date('M j, Y');
                $now = date('F j, Y, g:i a');
                $body = '<!DOCTYPE html><html><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1.0"><title>Invoice</title><style type="text/css">body{font-family:Arial,sans-serif;line-height:1.6;color:#333;width:800px;margin:0 auto;padding:0;-webkit-text-size-adjust:100%;-ms-text-size-adjust:100%}.email-container{width:800px;margin:0 auto;padding:20px}.header{text-align:center;margin-bottom:20px;border-bottom:1px solid #eee;padding-bottom:20px}.logo{max-height:60px;width:auto}.company-info{font-size:14px;color:#666;margin-top:10px}.invoice-title{font-size:24px;font-weight:bold;color:#0056b3;margin:20px 0}.invoice-meta{text-align:right;margin-bottom:20px}.status-badge{display:inline-block;padding:4px 8px;background-color:#28a745;color:white;border-radius:3px;font-weight:bold;font-size:12px}.divider{border-top:1px dashed #ccc;margin:20px 0}table{width:100%;border-collapse:collapse;margin:15px 0;border:1px solid #ddd}table th{background-color:#0056b3;color:white;padding:10px;text-align:left;font-weight:bold;border:1px solid #ddd}table td{padding:10px;border:1px solid #ddd}.text-right{text-align:right}.total-row td{font-weight:bold;background-color:#f8f9fa}.grand-total td{font-weight:bold;font-size:16px;color:#0056b3;background-color:rgba(0,86,179,0.1)}.paid-stamp{width:70px;height:auto;display:block;margin:0 auto}.footer{margin-top:30px;padding-top:20px;border-top:1px solid #eee;text-align:center;font-size:12px;color:#666}@media only screen and (max-width:600px){.email-container{padding:10px}.invoice-title{font-size:20px}table{font-size:14px}}</style></head><body><div class="email-container"><div class="header"><img src="https://navifinance.ct.ws/wp-content/uploads/2025/07/image-removebg-preview-2.png" alt="Dhani Finance Logo" class="logo" style="max-height:60px;"><div class="company-info"><strong>Navi Finance Pvt Ltd</strong><br>Phone: 8446262377 | Email: support@navifinance.ct.ws<br>GSTIN: 22ABCDE1234F1Z5</div></div><div class="invoice-title">INVOICE</div><div style="margin-bottom:20px;"><div style="float:left;width:60%;"><strong>Billed To:</strong><br>' . $name . '<br>' . esc_html($user['address'] ?? 'Roy Dental Maurya vihar colony Transport Nagar, Patna') . '<br>' . esc_html($user['state'] ?? 'Bihar') . ' - ' . esc_html($user['pincode'] ?? '800026') . '</div><div style="float:right;width:40%;text-align:right;"><strong>Invoice #:</strong> DK04582427<br><strong>Date:</strong> ' . $today . '<br><strong>Paid On Date:</strong> ' . $today . '<br><strong>Status:</strong> <span class="status-badge">PAID</span></div><div style="clear:both;"></div></div><div class="divider"></div><table cellpadding="0" cellspacing="0"><tr><th>Description</th><th class="text-right">Amount</th></tr><tr><td>Insurance Fees</td><td class="text-right">₹ ' . number_format($base, 2) . '</td></tr><tr><td>GST (18%)</td><td class="text-right">₹ ' . number_format($gst, 2) . '</td></tr><tr class="total-row"><td>Subtotal</td><td class="text-right">₹ ' . number_format($amount, 2) . '</td></tr><tr><td>Adjustments/Credits</td><td class="text-right">₹ 0.00</td></tr><tr class="grand-total"><td>TOTAL AMOUNT DUE</td><td class="text-right">₹ ' . number_format($amount, 2) . '</td></tr></table><div class="divider"></div><div style="margin-bottom:10px;"><strong>Payment Details</strong></div><table cellpadding="0" cellspacing="0"><tr><th>Date</th><th>Transaction ID</th><th>Status</th><th class="text-right">Amount</th></tr><tr><td>' . $today_short . '</td><td>' . $transaction_id . '</td><td><img src="https://navifinance.ct.ws/wp-content/uploads/2025/07/Paid-Stamp-PNG-Pic.png" class="paid-stamp" alt="Paid"></td><td class="text-right">₹ ' . number_format($amount, 2) . '</td></tr><tr class="total-row"><td colspan="3">Balance Due</td><td class="text-right">₹ 0.00</td></tr></table><div class="footer">Thank you for your business!<br>Navi Finance Pvt Ltd | Registered Office: Mumbai - Pune Road | CIN: U65929BR2020PTC000000<br>Invoice generated on ' . $now . '</div></div></body></html>';
                break;
            case 'noc_main':
                $subject = 'NOC Issued';
                $body = "Dear $name,<br><br>Your No Objection Certificate (NOC) for your loan has been issued.<br><br>Regards,<br>Navi Finance Team";
                break;
            case 'noc_paid':
                $subject = 'Invoice for NOC Fee Payment';
                $amount = is_numeric($noc_amount) ? (float)str_replace(',', '', $noc_amount) : 0;
                $gst = $amount * 0.18;
                $base = $amount * 0.82;
                $transaction_id = 'WUTCLS' . strtoupper(substr(md5($user['email'] . date('Y-m-d')), 0, 8));
                $today = date('F j, Y');
                $today_short = date('M j, Y');
                $now = date('F j, Y, g:i a');
                $body = '<!DOCTYPE html><html><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1.0"><title>Invoice</title><style type="text/css">body{font-family:Arial,sans-serif;line-height:1.6;color:#333;width:800px;margin:0 auto;padding:0;-webkit-text-size-adjust:100%;-ms-text-size-adjust:100%}.email-container{width:800px;margin:0 auto;padding:20px}.header{text-align:center;margin-bottom:20px;border-bottom:1px solid #eee;padding-bottom:20px}.logo{max-height:60px;width:auto}.company-info{font-size:14px;color:#666;margin-top:10px}.invoice-title{font-size:24px;font-weight:bold;color:#0056b3;margin:20px 0}.invoice-meta{text-align:right;margin-bottom:20px}.status-badge{display:inline-block;padding:4px 8px;background-color:#28a745;color:white;border-radius:3px;font-weight:bold;font-size:12px}.divider{border-top:1px dashed #ccc;margin:20px 0}table{width:100%;border-collapse:collapse;margin:15px 0;border:1px solid #ddd}table th{background-color:#0056b3;color:white;padding:10px;text-align:left;font-weight:bold;border:1px solid #ddd}table td{padding:10px;border:1px solid #ddd}.text-right{text-align:right}.total-row td{font-weight:bold;background-color:#f8f9fa}.grand-total td{font-weight:bold;font-size:16px;color:#0056b3;background-color:rgba(0,86,179,0.1)}.paid-stamp{width:70px;height:auto;display:block;margin:0 auto}.footer{margin-top:30px;padding-top:20px;border-top:1px solid #eee;text-align:center;font-size:12px;color:#666}@media only screen and (max-width:600px){.email-container{padding:10px}.invoice-title{font-size:20px}table{font-size:14px}}</style></head><body><div class="email-container"><div class="header"><img src="https://navifinance.ct.ws/wp-content/uploads/2025/07/image-removebg-preview-2.png" alt="Dhani Finance Logo" class="logo" style="max-height:60px;"><div class="company-info"><strong>Navi Finance Pvt Ltd</strong><br>Phone: 8446262377 | Email: support@navifinance.ct.ws<br>GSTIN: 22ABCDE1234F1Z5</div></div><div class="invoice-title">INVOICE</div><div style="margin-bottom:20px;"><div style="float:left;width:60%;"><strong>Billed To:</strong><br>' . $name . '<br>' . esc_html($user['address'] ?? 'Roy Dental Maurya vihar colony Transport Nagar, Patna') . '<br>' . esc_html($user['state'] ?? 'Bihar') . ' - ' . esc_html($user['pincode'] ?? '800026') . '</div><div style="float:right;width:40%;text-align:right;"><strong>Invoice #:</strong> DK04582427<br><strong>Date:</strong> ' . $today . '<br><strong>Paid On Date:</strong> ' . $today . '<br><strong>Status:</strong> <span class="status-badge">PAID</span></div><div style="clear:both;"></div></div><div class="divider"></div><table cellpadding="0" cellspacing="0"><tr><th>Description</th><th class="text-right">Amount</th></tr><tr><td>NOC Fees</td><td class="text-right">₹ ' . number_format($base, 2) . '</td></tr><tr><td>GST (18%)</td><td class="text-right">₹ ' . number_format($gst, 2) . '</td></tr><tr class="total-row"><td>Subtotal</td><td class="text-right">₹ ' . number_format($amount, 2) . '</td></tr><tr><td>Adjustments/Credits</td><td class="text-right">₹ 0.00</td></tr><tr class="grand-total"><td>TOTAL AMOUNT DUE</td><td class="text-right">₹ ' . number_format($amount, 2) . '</td></tr></table><div class="divider"></div><div style="margin-bottom:10px;"><strong>Payment Details</strong></div><table cellpadding="0" cellspacing="0"><tr><th>Date</th><th>Transaction ID</th><th>Status</th><th class="text-right">Amount</th></tr><tr><td>' . $today_short . '</td><td>' . $transaction_id . '</td><td><img src="https://navifinance.ct.ws/wp-content/uploads/2025/07/Paid-Stamp-PNG-Pic.png" class="paid-stamp" alt="Paid"></td><td class="text-right">₹ ' . number_format($amount, 2) . '</td></tr><tr class="total-row"><td colspan="3">Balance Due</td><td class="text-right">₹ 0.00</td></tr></table><div class="footer">Thank you for your business!<br>Navi Finance Pvt Ltd | Registered Office: Mumbai - Pune Road | CIN: U65929BR2020PTC000000<br>Invoice generated on ' . $now . '</div></div></body></html>';
                break;
            case 'agreement_main':
                $date = date('F j, Y');
                $full_name = esc_html($user['full_name']);
                $address = esc_html($user['address'] ?? '');
                $district = esc_html($user['district'] ?? '');
                $state = esc_html($user['state'] ?? '');
                $pincode = esc_html($user['pincode'] ?? '');
                $pan = esc_html($user['pan'] ?? '');
                $aadhar = esc_html($user['aadhar'] ?? '');
                $loan_type = esc_html($user['loan_type'] ?? '');
                $loan_amount = esc_html($user['loan_amount'] ?? '');
                $interest = esc_html($user['interest'] ?? '');
                $emi = esc_html($user['emi'] ?? '');
                $loan_tenure = esc_html($user['loan_tenure'] ?? '');
                $subject = 'Loan Agreement Letter';
                $body = '<!DOCTYPE html>
<html>
<head>
  <meta charset="UTF-8">
  <title>Loan Agreement Letter</title>
  <style>
    body { font-family: Arial, sans-serif; background-color: #f9f9f9; margin: 0; padding: 20px; line-height: 1.6; }
    .container { width: 800px; margin: 0 auto; padding: 40px; background-color: white; box-shadow: 0 0 10px rgba(0,0,0,0.1); }
    .stamp-paper { display: block; width: 750px; margin: 0 auto 30px; text-align: center; }
    .header { text-align: center; margin-bottom: 30px; }
    .header h1 { font-size: 24px; letter-spacing: 2px; margin: 20px 0; text-transform: uppercase; color: #333; }
    .header p {  text-align: center; margin: 10px 0; font-weight: bold; font-size: 16px; }
    h2 { font-size: 18px; margin: 25px 0 15px 0; text-transform: uppercase; color: #333; text-align: center; }
    p { margin: 15px 0; font-size: 15px; color: #444; text-align: justify; }
    ol { margin: 15px 0; padding-left: 25px; }
    li { margin-bottom: 12px; font-size: 15px; text-align: justify; }
    .signature { margin-top: 40px; border-top: 1px solid #eee; padding-top: 20px; text-align: center; }
    .signature-images { display: flex; justify-content: space-around; margin: 20px 0; }
    .signature-image { max-width: 200px; height: auto; }
    .note { margin-top: 30px; font-style: italic; font-size: 14px; color: #666; text-align: center; }
    .parties { margin-bottom: 30px; text-align: center; }
    .parties p { margin-bottom: 10px; text-align: center; }
    .parties strong { display: block; margin: 15px 0; text-align: center; }
    strong { font-weight: bold; color: #333; }
    .document-info { display: block; margin: 5px 0; }
    .party-section { margin: 20px 0; }
    .section-title { font-weight: bold; text-align: center; margin: 15px 0; }
  </style>
</head>
<body>
  <div class="container">
    <img src="https://navifinance.ct.ws/wp-content/uploads/2025/07/stamp-papaer.jpg" alt="Stamp Paper" class="stamp-paper">
    <div class="header">
      <h1>LOAN AGREEMENT</h1>
      <p><strong>THIS LOAN AGREEMENT (this "Agreement") dated this ' . $date . '</strong></p>
    </div>
    <div class="parties">
      <h2>BETWEEN</h2>
      <div class="party-section">
        <p>
          Navi Finance Private Limited, D 114, 1st Floor, Eastern Business District, Ganesh Nagar, Bhandup West, Mumbai, Maharashtra (400078)
        </p>
        <p>(the "Lender")</p>
        <strong>OF THE FIRST PART</strong>
      </div>
      <h2>AND</h2>
      <div class="party-section">
        <p>
          ' . $full_name . ' of ' . $address . ', ' . $district . ', ' . $state . ' - ' . $pincode . '
        </p>
        <p>
          <span class="document-info">Document: ' . $pan . ' / ' . $aadhar . '</span>
          <span class="document-info">Proposal: ' . $loan_type . '</span>
        </p>
        <p>(the "Borrower")</p>
        <strong>OF THE SECOND PART</strong>
      </div>
    </div>
    <p>
      IN CONSIDERATION OF the Lender loaning certain monies (the "Loan") to the Borrower, and the Borrower repaying the Loan to the Lender, both parties agree to keep, perform and fulfil the promises and conditions set out in this Agreement:
    </p>
    <h2>Loan Amount & Interest</h2>
    <ol>
      <li>The Lender promises to loan Rs ' . $loan_amount . ' to the Borrower and the Borrower promises to repay this principal amount to the Lender, with interest payable on the unpaid principal at the rate of ' . $interest . '% per annum, calculated yearly not in advance.</li>
    </ol>
    <h2>Payment</h2>
    <ol start="2">
      <li>This Loan will be repaid in consecutive monthly instalments of principal and interest of Rs ' . $emi . ' on the first day of each month commencing the month following the beginning of the loan under this Agreement and continuing until ' . $loan_tenure . ', with the balance then owing under this Agreement being paid at that time.</li>
    </ol>
    <h2>Default</h2>
    <ol start="3">
      <li>Notwithstanding anything to the contrary in this Agreement, if the Borrower defaults in the performance of any obligation under this Agreement, then the Lender may declare the principal amount owing and interest due under this Agreement at that time to be immediately due and payable.</li>
      <li>Further, if the Lender declares the principal amount owing under this Agreement to be immediately due and payable, and the Borrower fails to provide full payment, interest at the rate of 1.00 per cent per annum, calculated yearly not in advance, will be charged on the outstanding amount, commencing the day the principal amount is declared due and payable, until full payment is received by the Lender.</li>
    </ol>
    <h2>Governing Law</h2>
    <ol start="5">
      <li>This Agreement will be construed in accordance with and governed by the laws of the State of Maharashtra.</li>
      <li>The Borrower shall be liable for all costs, expenses and expenditures incurred including, without limitation, the complete legal costs of the Lender incurred by enforcing this Agreement as a result of any default by the Borrower and such costs will be added to the principal then outstanding and shall be due and payable by the Borrower to the Lender immediately upon demand of the Lender.</li>
    </ol>
    <h2>Binding Effect</h2>
    <ol start="7">
      <li>This Agreement will pass to the benefit of and be binding upon the respective heirs, executors, administrators, successors and permitted assigns of the Borrower and Lender. Borrower waives presentment for payment, notice of non-payment, protest, and notice of protest.</li>
    </ol>
    <h2>Amendments</h2>
    <ol start="8">
      <li>This Agreement may only be amended or modified by a written instrument executed by both the Borrower and the Lender.</li>
    </ol>
    <h2>Severability</h2>
    <ol start="9">
      <li>The clauses and paragraphs contained in this Agreement are intended to be read and construed independently of each other. If any term, covenant, condition or provision of this Agreement is held by a court of competent jurisdiction to be invalid, void or unenforceable, it is the parties intention that such provision be reduced in scope by the court only to the extent deemed necessary by that court to render the provision reasonable and enforceable and the remainder of the provisions of this Agreement will in no way be affected, impaired or invalidated as a result.</li>
    </ol>
    <h2>General Provisions</h2>
    <ol start="10">
      <li>Headings are inserted for the convenience of the parties only and are not to be considered when interpreting this Agreement. Words in the singular mean and include the plural and vice versa. Words in the masculine mean and include the feminine and vice versa.</li>
    </ol>
    <h2>Entire Agreement</h2>
    <ol start="11">
      <li>This Agreement constitutes the entire agreement between the parties and there are no further items or provisions, either oral or otherwise.</li>
    </ol>
    <div class="signature">
      <p>IN WITNESS WHEREOF, the parties have duly affixed their signatures under hand and seal on this ' . $date . '</p>
      <p><strong>SIGNED, SEALED, AND DELIVERED</strong></p>
      <div class="signature-images">
        <div>
          <p>Lender Signature</p>
          <img src="https://navifinance.ct.ws/wp-content/uploads/2025/07/image-removebg-preview-1.png" alt="Borrower\'s Signature" class="signature-image">
        </div>
        <div>
          <p>Official Stamp</p>
          <img src="https://navifinance.ct.ws/wp-content/uploads/2025/07/stamp-removebg-preview.png" alt="Official Stamp" class="signature-image">
        </div>
      </div>
      <p>this ' . $date . '<br>Navi Finance</p>
      <p><strong>SIGNED, SEALED, AND DELIVERED</strong></p>
      <p>this ' . $date . '</p>
    </div>
  </div>
</body>
</html>';
                break;
            default:
                $subject = 'Navi Finance Loan Email';
                $body = "Dear $name,<br><br>This is a notification regarding your loan application.<br><br>Regards,<br>Navi Finance Team";
        }
        return [$subject, $body];
    }

    private function generate_repayment_schedule($emi, $loan_amount, $interest_rate, $loan_tenure) {
        $emi = floatval(str_replace(',', '', $emi));
        $principal = floatval(str_replace(',', '', $loan_amount));
        $rate = floatval(str_replace('%', '', $interest_rate));
        if ($rate > 1) $rate = $rate / 100; // If not already in decimal
        $monthly_rate = $rate / 12;
        $months = intval($loan_tenure);
        $scheduleHtml = '';
        $totalInterest = 0;
        $remaining = $principal;
        for ($i = 1; $i <= $months; $i++) {
            $interest = $remaining * $monthly_rate;
            $principal_payment = $emi - $interest;
            $remaining -= $principal_payment;
            if ($remaining < 0) $remaining = 0;
            $totalInterest += $interest;
            $scheduleHtml .= '<tr>'
                . '<td>' . $i . '</td>'
                . '<td>' . number_format($emi, 2) . '</td>'
                . '<td>' . number_format($interest, 2) . '</td>'
                . '<td>' . number_format($principal_payment, 2) . '</td>'
                . '<td>' . number_format($remaining, 2) . '</td>'
                . '</tr>';
        }
        $totalPayment = $emi * $months;
        return [
            'scheduleHtml' => $scheduleHtml,
            'totalInterest' => number_format($totalInterest, 2),
            'totalPayment' => number_format($totalPayment, 2)
        ];
    }
}

// Initialize the plugin
Dhani_Finance_Emailer::get_instance();
?>
