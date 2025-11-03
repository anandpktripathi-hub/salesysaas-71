<?php

namespace App\Services;

use App\Models\Invoice;
use App\Models\InvoicePayment;
use Illuminate\Support\Facades\Log;

class InvoicePaymentService
{
    /**
     * Process a payment for an invoice
     */
    public function processPayment(array $paymentData)
    {
        $invoice = Invoice::findOrFail($paymentData['invoice_id']);
        
        // Validate payment amount and type
        $validation = $invoice->validatePaymentAmount($paymentData['amount'], $paymentData['payment_type']);
        if (!$validation['valid']) {
            throw new \InvalidArgumentException($validation['message']);
        }
        
        // Create payment record
        $payment = InvoicePayment::create([
            'invoice_id' => $paymentData['invoice_id'],
            'amount' => $paymentData['amount'],
            'payment_type' => $paymentData['payment_type'],
            'payment_method' => $paymentData['payment_method'],
            'payment_id' => $paymentData['payment_id'],
            'status' => $paymentData['status'] ?? 'completed',
            'processed_at' => $paymentData['status'] === 'completed' ? now() : null,
            'notes' => $paymentData['notes'] ?? "Invoice #{$invoice->invoice_number} - {$paymentData['payment_type']} payment",
        ]);
        
        // Update invoice status if payment is completed
        if ($payment->status === 'completed') {
            $invoice->updatePaymentStatus();
        }
        
        // Log payment activity
        Log::info('Invoice payment processed', [
            'invoice_id' => $invoice->id,
            'payment_id' => $payment->id,
            'amount' => $payment->amount,
            'payment_type' => $payment->payment_type,
            'payment_method' => $payment->payment_method,
            'status' => $payment->status
        ]);
        
        return $payment;
    }
    
    /**
     * Approve a pending payment
     */
    public function approvePayment($paymentId, $notes = null)
    {
        $payment = InvoicePayment::where('payment_id', $paymentId)
            ->where('status', 'pending')
            ->firstOrFail();
            
        $payment->update([
            'status' => 'completed',
            'processed_at' => now(),
            'notes' => $payment->notes . ($notes ? ' | Approved: ' . $notes : ' | Approved')
        ]);
        
        // Update invoice status
        $payment->invoice->updatePaymentStatus();
        
        Log::info('Payment approved', [
            'payment_id' => $paymentId,
            'invoice_id' => $payment->invoice_id,
            'amount' => $payment->amount
        ]);
        
        return $payment;
    }
    
    /**
     * Reject a pending payment
     */
    public function rejectPayment($paymentId, $reason = null)
    {
        $payment = InvoicePayment::where('payment_id', $paymentId)
            ->where('status', 'pending')
            ->firstOrFail();
            
        $payment->update([
            'status' => 'failed',
            'notes' => $payment->notes . ($reason ? ' | Rejected: ' . $reason : ' | Rejected')
        ]);
        
        Log::info('Payment rejected', [
            'payment_id' => $paymentId,
            'invoice_id' => $payment->invoice_id,
            'reason' => $reason
        ]);
        
        return $payment;
    }
    
    /**
     * Get payment summary for an invoice
     */
    public function getPaymentSummary($invoiceId)
    {
        $invoice = Invoice::findOrFail($invoiceId);
        
        return [
            'invoice_id' => $invoice->id,
            'invoice_number' => $invoice->invoice_number,
            'total_amount' => $invoice->total_amount,
            'total_paid' => $invoice->getTotalPaidAmount(),
            'remaining_amount' => $invoice->getRemainingAmount(),
            'is_fully_paid' => $invoice->isFullyPaid(),
            'is_partially_paid' => $invoice->isPartiallyPaid(),
            'payment_status' => $invoice->status,
            'payments' => $invoice->payments()->orderBy('created_at', 'desc')->get()
        ];
    }
    
    /**
     * Validate payment method configuration
     */
    public function validatePaymentMethodConfig($paymentMethod, $companyId)
    {
        $settings = \App\Models\PaymentSetting::getUserSettings($companyId);
        switch ($paymentMethod) {
            case 'stripe':
                return isset($settings['stripe_secret']) && isset($settings['stripe_key']) 
                    && !empty($settings['stripe_secret']) && !empty($settings['stripe_key']);
                    
            case 'paypal':
                return isset($settings['paypal_client_id']) && isset($settings['paypal_client_secret'])
                    && !empty($settings['paypal_client_id']) && !empty($settings['paypal_client_secret']);
                    
            case 'bank':
                return isset($settings['bank_detail']) && !empty($settings['bank_detail']);
                
            default:
                return false;
        }
    }
}