<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Models\SmsTemplate;
use Illuminate\Database\Seeder;

class SmsTemplateSeeder extends Seeder
{
    public function run(): void
    {
        $templates = [
            [
                'key' => 'otp_registration',
                'name' => 'Registration OTP',
                'content_en' => 'Your B2Bhaat registration OTP is {otp_code}. Valid for {expiry_minutes} minutes.',
                'content_bn' => 'আপনার B2Bhaat রেজিস্ট্রেশন ওটিপি হল {otp_code}। মেয়াদ {expiry_minutes} মিনিট।',
                'placeholders' => ['otp_code', 'expiry_minutes'],
                'is_active' => true,
            ],
            [
                'key' => 'otp_login',
                'name' => 'Login OTP',
                'content_en' => 'Your B2Bhaat login OTP is {otp_code}. Valid for {expiry_minutes} minutes.',
                'content_bn' => 'আপনার B2Bhaat লগইন ওটিপি হল {otp_code}। মেয়াদ {expiry_minutes} মিনিট।',
                'placeholders' => ['otp_code', 'expiry_minutes'],
                'is_active' => true,
            ],
            [
                'key' => 'otp_password_reset',
                'name' => 'Password Reset OTP',
                'content_en' => 'Your B2Bhaat password reset OTP is {otp_code}. Valid for {expiry_minutes} minutes.',
                'content_bn' => 'আপনার B2Bhaat পাসওয়ার্ড রিসেট ওটিপি হল {otp_code}। মেয়াদ {expiry_minutes} মিনিট।',
                'placeholders' => ['otp_code', 'expiry_minutes'],
                'is_active' => true,
            ],
            [
                'key' => 'order_confirmation',
                'name' => 'Order Confirmation',
                'content_en' => 'Dear {customer_name}, order #{order_number} confirmed! Total: BDT {order_total}. Invoice: {invoice_url}. Tracking: {tracking_url}. Thanks for shopping with B2Bhaat.',
                'content_bn' => 'প্রিয় {customer_name}, আপনার #{order_number} অর্ডার সফলভাবে গৃহীত হয়েছে! মোট: {order_total} টাকা। ইনভয়েস: {invoice_url}। ট্র্যাকিং: {tracking_url}। সাথে থাকার জন্য ধন্যবাদ।',
                'placeholders' => ['customer_name', 'order_number', 'order_total', 'invoice_url', 'tracking_url'],
                'is_active' => true,
            ],
            [
                'key' => 'order_invoice_link',
                'name' => 'Order Invoice Voucher',
                'content_en' => 'Your B2Bhaat order #{order_number} invoice is ready: {invoice_url}',
                'content_bn' => 'আপনার B2Bhaat অর্ডার #{order_number} এর ইনভয়েস লিংক: {invoice_url}',
                'placeholders' => ['customer_name', 'order_number', 'invoice_url'],
                'is_active' => true,
            ],
            [
                'key' => 'order_tracking_update',
                'name' => 'Order Status & Tracking Update',
                'content_en' => 'Order #{order_number}: {order_status}. Track it here: {tracking_url}',
                'content_bn' => 'আপনার অর্ডার #{order_number} এর বর্তমান স্ট্যাটাস: {order_status}। ট্র্যাকিং লিংক: {tracking_url}',
                'placeholders' => ['customer_name', 'order_number', 'order_status', 'tracking_url', 'courier_name', 'tracking_number'],
                'is_active' => true,
            ],
            [
                'key' => 'seller_new_order',
                'name' => 'Seller: New Order',
                'content_en' => 'New order #{order_number} on {store_name}: {item_count} item(s), BDT {order_total}. Please prepare it: {seller_orders_url}',
                'content_bn' => '{store_name}-এ নতুন অর্ডার #{order_number}: {item_count}টি পণ্য, {order_total} টাকা। প্রস্তুত করুন: {seller_orders_url}',
                'placeholders' => ['order_number', 'item_count', 'order_total', 'seller_orders_url', 'store_name'],
                'is_active' => true,
            ],
            [
                'key' => 'seller_payment_reminder',
                'name' => 'Seller payment reminder',
                'content_en' => 'Dear {store_name}, you owe B2Bhaat BDT {amount_owed} (due {due_date}). Please pay here: {billing_url}',
                'content_bn' => 'প্রিয় {store_name}, B2Bhaat-এ আপনার {amount_owed} টাকা বাকি (শেষ তারিখ {due_date})। পরিশোধ করুন: {billing_url}',
                'placeholders' => ['store_name', 'amount_owed', 'due_date', 'billing_url'],
                'is_active' => true,
            ],
            [
                'key' => 'self_delivery_handover_code',
                'name' => 'Buyer: Delivery Code (seller delivers)',
                'content_en' => 'B2Bhaat: your parcel from {store_name} (order #{order_number}) is on the way.{cash_note} Check the parcel, then give code {handover_code} to the delivery person. Do not share it before. Track: {tracking_url}',
                'content_bn' => 'B2Bhaat: {store_name} থেকে আপনার পার্সেল (অর্ডার #{order_number}) আসছে।{cash_note} পার্সেল দেখে নিয়ে ডেলিভারি ম্যানকে কোড {handover_code} দিন। আগে দেবেন না। ট্র্যাক: {tracking_url}',
                'placeholders' => ['order_number', 'store_name', 'handover_code', 'cash_note', 'tracking_url'],
                'is_active' => true,
            ],
            [
                'key' => 'self_delivery_arrival_check',
                'name' => 'Buyer: Did your parcel arrive? (seller delivers)',
                'content_en' => 'B2Bhaat: did your parcel from {store_name} (order #{order_number}) arrive? Please tap "I received it" or "I didn\'t get it": {tracking_url} If we hear nothing, it counts as delivered in {days} days.',
                'content_bn' => 'B2Bhaat: {store_name} থেকে আপনার পার্সেল (অর্ডার #{order_number}) কি পেয়েছেন? "পেয়েছি" বা "পাইনি" চাপুন: {tracking_url} কোনো উত্তর না পেলে {days} দিন পর এটি ডেলিভারড ধরা হবে।',
                'placeholders' => ['order_number', 'store_name', 'tracking_url', 'days'],
                'is_active' => true,
            ],
            [
                'key' => 'self_delivery_refusal_reported',
                'name' => 'Buyer: Seller says you refused the parcel',
                'content_en' => 'B2Bhaat: {store_name} says you refused your parcel (order #{order_number}). If you did receive it, tap "I received it": {tracking_url}',
                'content_bn' => 'B2Bhaat: {store_name} জানিয়েছে আপনি পার্সেল (অর্ডার #{order_number}) নেননি। আপনি পেয়ে থাকলে "পেয়েছি" চাপুন: {tracking_url}',
                'placeholders' => ['order_number', 'store_name', 'tracking_url'],
                'is_active' => true,
            ],
            [
                'key' => 'self_delivery_decision_buyer',
                'name' => 'Buyer: Admin decided a delivery request',
                'content_en' => 'B2Bhaat: we reviewed your parcel from {store_name} (order #{order_number}). It is recorded as {outcome}. Details: {tracking_url}',
                'content_bn' => 'B2Bhaat: {store_name} থেকে আপনার পার্সেল (অর্ডার #{order_number}) আমরা যাচাই করেছি। এটি {outcome} হিসেবে রেকর্ড হয়েছে। বিস্তারিত: {tracking_url}',
                'placeholders' => ['order_number', 'store_name', 'tracking_url', 'outcome'],
                'is_active' => true,
            ],
            [
                'key' => 'self_delivery_decision_seller',
                'name' => 'Seller: Admin decided a delivery request',
                'content_en' => '{store_name}: admin reviewed parcel #{order_number} you delivered yourself. It is recorded as {outcome}: {seller_orders_url}',
                'content_bn' => '{store_name}: আপনার নিজে ডেলিভারি করা পার্সেল #{order_number} অ্যাডমিন যাচাই করেছেন। এটি {outcome} হিসেবে রেকর্ড হয়েছে: {seller_orders_url}',
                'placeholders' => ['order_number', 'store_name', 'seller_orders_url', 'outcome'],
                'is_active' => true,
            ],
            [
                'key' => 'wholesale_approved',
                'name' => 'Wholesale Account Approved',
                'content_en' => 'Dear {customer_name}, your wholesale account on {store_name} is approved. Sign in to see bulk prices: {shop_url}',
                'content_bn' => 'প্রিয় {customer_name}, {store_name}-এ আপনার হোলসেল অ্যাকাউন্ট অনুমোদিত হয়েছে। পাইকারি দাম দেখতে সাইন ইন করুন: {shop_url}',
                'placeholders' => ['customer_name', 'store_name', 'shop_url'],
                'is_active' => true,
            ],
            [
                'key' => 'wholesale_rejected',
                'name' => 'Wholesale Application Not Approved',
                'content_en' => 'Dear {customer_name}, your wholesale application on {store_name} was not approved: {reason}. You can apply again: {apply_url}',
                'content_bn' => 'প্রিয় {customer_name}, {store_name}-এ আপনার হোলসেল আবেদন অনুমোদিত হয়নি: {reason}। আবার আবেদন করতে পারেন: {apply_url}',
                'placeholders' => ['customer_name', 'store_name', 'reason', 'apply_url'],
                'is_active' => true,
            ],
            [
                'key' => 'wholesale_withdrawn',
                'name' => 'Wholesale Access Withdrawn',
                'content_en' => 'Dear {customer_name}, your wholesale access on {store_name} has been withdrawn: {reason}. You can still shop at retail prices, or apply again: {apply_url}',
                'content_bn' => 'প্রিয় {customer_name}, {store_name}-এ আপনার হোলসেল সুবিধা বন্ধ করা হয়েছে: {reason}। আপনি খুচরা দামে কেনাকাটা চালিয়ে যেতে পারেন, অথবা আবার আবেদন করুন: {apply_url}',
                'placeholders' => ['customer_name', 'store_name', 'reason', 'apply_url'],
                'is_active' => true,
            ],
        ];

        foreach ($templates as $template) {
            SmsTemplate::updateOrCreate(['key' => $template['key']], $template);
        }
    }
}
