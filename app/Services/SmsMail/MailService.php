<?php

namespace App\Services\SmsMail;

use App\Mail\CustomizeMail;
use App\Mail\CustomMail;
use App\Mail\InvoiceMail;
use App\Mail\ReminderMail;
use App\Mail\SignUpMail;
use App\Mail\SubscriptionSuccessMail;
use App\Mail\ProductOrderSuccessMail;
use App\Mail\RentPaymentSuccessMail;
use App\Mail\ThankYouMail;
use App\Mail\UserEmailVerification;
use App\Mail\WelcomeMail;
use App\Mail\SubscriptionReminderMail;
use App\Models\MailHistory;
use App\Traits\ResponseTrait;
use Exception;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;

class MailService
{
    use ResponseTrait;

    /** When the last email of the most recent sendOwnerMail() call is scheduled to go out. */
    public static $lastOwnerMailEta = null;

    public function getAllDataByOwnerId()
    {
        $histories = MailHistory::query()->where('owner_user_id', auth()->id());

        return datatables($histories)
            ->addIndexColumn()
            ->addColumn('date', function ($history) {
                return date('Y-m-d', strtotime($history->date));
            })
            ->addColumn('message', function ($history) {
                return Str::limit($history->message, 40, '...');
            })
            ->addColumn('email', function ($history) {
                return $history->email;
            })
            ->addColumn('status', function ($history) {
                if ($history->status == MAIL_STATUS_DELIVERED) {
                    return '<div class="status-btn status-btn-blue font-13 radius-4">Delivered</div>';
                } else {
                    return '<div class="status-btn status-btn-orange font-13 radius-4" title="' . $history->error . '">Failed</div>';
                }
            })
            ->rawColumns(['date', 'message', 'email', 'status'])
            ->make(true);
    }

    public static function sendMail($emails = [], $subject = null, $message = null, $ownerUserId = null)
    {
        if (config('mail.status') == 1 && config('mail.mailers.smtp.username')) {
            if (count($emails)) {
                foreach ($emails as $key => $email) {
                    try {
                        if (filter_var($email, FILTER_VALIDATE_EMAIL)) {
                            $details['subject'] = $subject;
                            $details['message'] = $message;
                            // send mail
                            Mail::to($email)->send(new CustomMail($details));
                            // log generate
                            Log::channel('sms-mail')->info('email : ' . $email . ', subject : ' . $subject . ', message : ' . $message . 'key : ' . $key . ', date : ' . date('d-m-Y'));
                            self::historyStore($ownerUserId, $email, $subject, $message, SMS_STATUS_DELIVERED);
                        } else {
                            throw new Exception('Email ' . $email . ' is not valid');
                        }
                    } catch (Exception $e) {
                        Log::channel('sms-mail')->info($e->getMessage());
                        self::historyStore($ownerUserId, $email, $subject, $message, SMS_STATUS_FAILED, $e->getMessage());
                    }
                }
                return 'success';
            } else {
                return __('No email found');
            }
        } else {
            return __('Smtp setting not enabled');
        }
    }

    /**
     * Owner-written mail (the manual "Email tenants" tool). Same delivery + history as sendMail,
     * but attributed to the owner (From display name, Reply-To, authorship footer — see
     * CustomMail) and with the owner's text ESCAPED: it is plain text, never HTML, so an owner
     * can't inject links/markup that would go out under our brand.
     */
    public static function sendOwnerMail(array $emails, string $subject, string $plainMessage, \App\Models\User $owner)
    {
        if (!(config('mail.status') == 1 && config('mail.mailers.smtp.username'))) {
            return __('Smtp setting not enabled');
        }
        $emails = array_values(array_unique(array_filter($emails)));
        if (!count($emails)) {
            return __('No email found');
        }

        $name = trim(($owner->first_name ?? '') . ' ' . ($owner->last_name ?? '')) ?: __('Your landlord');
        $details = [
            'subject' => $subject,
            'message' => nl2br(e($plainMessage)),
            'sender'  => ['name' => $name, 'email' => $owner->email, 'ref' => 'O' . $owner->id . '-' . now()->format('YmdHi')],
        ];

        // PACED like Admin → Affiliates → Outreach: one queued job per recipient, spaced so ALL owner
        // mail combined stays under owner_mail_send_per_hour (default 60/hour). The pace is one shared
        // slot clock across every owner, so simultaneous sends queue behind each other instead of
        // bursting past the host's hourly cap. Budget: the host cap (~200/hour) is shared by ALL mail
        // from the domain — outreach (100) + owner mail (60) leaves ~40/hour for receipts/invoices.
        $perHour = max(1, (int) getOption('owner_mail_send_per_hour', 60));
        $spacing = 3600 / $perHour;
        $lastAt  = now();
        \Illuminate\Support\Facades\Cache::lock('owner-mail:pace', 10)->block(5, function () use ($emails, $details, $owner, $plainMessage, $spacing, &$lastAt) {
            $slot = max(microtime(true), (float) \Illuminate\Support\Facades\Cache::get('owner-mail:next-slot', 0));
            foreach ($emails as $email) {
                if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
                    self::historyStore($owner->id, $email, $details['subject'], $plainMessage, SMS_STATUS_FAILED, 'Email ' . $email . ' is not valid');
                    continue;
                }
                $at = \Illuminate\Support\Carbon::createFromTimestamp((int) ceil($slot));
                \App\Jobs\SendOwnerMailJob::dispatch($email, $details, (int) $owner->id, $plainMessage)->delay($at);
                $lastAt = $at;
                $slot  += $spacing;
            }
            \Illuminate\Support\Facades\Cache::put('owner-mail:next-slot', $slot, now()->addDays(2));
        });
        self::$lastOwnerMailEta = $lastAt;
        return 'success';
    }

    public static function sendSignUpMail($emails = [], $subject = null, $message = null, $ownerUserId = null, $password = null)
    {
        if (config('mail.status') == 1 && config('mail.mailers.smtp.username')) {
            if (count($emails)) {
                foreach ($emails as $key => $email) {
                    try {
                        if (filter_var($email, FILTER_VALIDATE_EMAIL)) {
                            $details['subject'] = $subject;
                            $details['message'] = $message;
                            $details['email'] = $email;
                            $details['password'] = $password;
                            // send mail
                            Mail::to($email)->send(new SignUpMail($details));
                            // log generate
                            Log::channel('sms-mail')->info('email : ' . $email . ', subject : ' . $subject . ', message : ' . $message . 'key : ' . $key . ', date : ' . date('d-m-Y'));
                            self::historyStore($ownerUserId, $email, $subject, $message, SMS_STATUS_DELIVERED);
                        } else {
                            throw new Exception('Email ' . $email . ' is not valid');
                        }
                    } catch (Exception $e) {
                        Log::channel('sms-mail')->info($e->getMessage());
                        self::historyStore($ownerUserId, $email, $subject, $message, SMS_STATUS_FAILED, $e->getMessage());
                    }
                }
                return 'success';
            } else {
                return __('No email found');
            }
        } else {
            return __('Smtp setting not enabled');
        }
    }

    /** @param array $extra optional template data (e.g. ['team_lead' => name] for a team-program recruit) */
    public static function sendWelcomeMail($emails = [], $subject = null, $message = null, $ownerUserId = null, array $extra = [])
    {
        if (config('mail.status') == 1 && config('mail.mailers.smtp.username')) {
            if (count($emails)) {
                foreach ($emails as $key => $email) {
                    try {
                        if (filter_var($email, FILTER_VALIDATE_EMAIL)) {
                            $details = $extra;
                            $details['subject'] = $subject;
                            $details['message'] = $message;
                            // send mail
                            Mail::to($email)->send(new WelcomeMail($details));
                            // log generate
                            Log::channel('sms-mail')->info('email : ' . $email . ', subject : ' . $subject . ', message : ' . $message . 'key : ' . $key . ', date : ' . date('d-m-Y'));
                            self::historyStore($ownerUserId, $email, $subject, $message, SMS_STATUS_DELIVERED);
                        } else {
                            throw new Exception('Email ' . $email . ' is not valid');
                        }
                    } catch (Exception $e) {
                        Log::channel('sms-mail')->info($e->getMessage());
                        self::historyStore($ownerUserId, $email, $subject, $message, SMS_STATUS_FAILED, $e->getMessage());
                    }
                }
                return 'success';
            } else {
                return __('No email found');
            }
        } else {
            return __('Smtp setting not enabled');
        }
    }

    public static function sendUserEmailVerificationMail($emails = [], $subject = null, $message = null, $user = null, $ownerUserId = null)
    {
        if (config('mail.status') == 1 && config('mail.mailers.smtp.username')) {
            if (count($emails)) {
                foreach ($emails as $key => $email) {
                    try {
                        if (filter_var($email, FILTER_VALIDATE_EMAIL)) {
                            $details['subject'] = $subject;
                            $details['message'] = $message;
                            $details['user'] = $user;
                            // send mail
                            Mail::to($email)->send(new UserEmailVerification($details));
                            // log generate
                            Log::channel('sms-mail')->info('email : ' . $email . ', subject : ' . $subject . ', message : ' . $message . 'key : ' . $key . ', date : ' . date('d-m-Y'));
                            self::historyStore($ownerUserId, $email, $subject, $message, SMS_STATUS_DELIVERED);
                        } else {
                            throw new Exception('Email ' . $email . ' is not valid');
                        }
                    } catch (Exception $e) {
                        Log::channel('sms-mail')->info($e->getMessage());
                        self::historyStore($ownerUserId, $email, $subject, $message, SMS_STATUS_FAILED, $e->getMessage());
                    }
                }
                return 'success';
            } else {
                return __('No email found');
            }
        } else {
            return __('Smtp setting not enabled');
        }
    }

    public static function sendReminderMail($emails = [], $subject = null, $message = null, $ownerUserId = null)
    {
        if (config('mail.status') == 1 && config('mail.mailers.smtp.username')) {
            if (count($emails)) {
                foreach ($emails as $key => $email) {
                    try {
                        if (filter_var($email, FILTER_VALIDATE_EMAIL)) {
                            $details['subject'] = $subject;
                            $details['message'] = $message;
                            // send mail
                            Mail::to($email)->send(new ReminderMail($details));
                            // log generate
                            Log::channel('sms-mail')->info('email : ' . $email . ', subject : ' . $subject . ', message : ' . $message . 'key : ' . $key . ', date : ' . date('d-m-Y'));
                            self::historyStore($ownerUserId, $email, $subject, $message, SMS_STATUS_DELIVERED);
                        } else {
                            throw new Exception('Email ' . $email . ' is not valid');
                        }
                    } catch (Exception $e) {
                        Log::channel('sms-mail')->info($e->getMessage());
                        self::historyStore($ownerUserId, $email, $subject, $message, SMS_STATUS_FAILED, $e->getMessage());
                    }
                }
                return 'success';
            } else {
                return __('No email found');
            }
        } else {
            return __('Smtp setting not enabled');
        }
    }

    public static function sendSubscriptionSuccessMail($ownerUserId, $emails = [], $subject = null, $message = null, $title = null, $method = null, $status = null, $amount = 0, $duration = 30)
    {
        if (config('mail.status') == 1 && config('mail.mailers.smtp.username')) {
            if (count($emails)) {
                foreach ($emails as $key => $email) {
                    try {
                        if (filter_var($email, FILTER_VALIDATE_EMAIL)) {
                            $details['subject'] = $subject;
                            $details['message'] = $message;
                            $details['title'] = $title;
                            $details['method'] = $method;
                            $details['status'] = $status;
                            $details['amount'] = $amount;
                            $details['duration'] = $duration;
                            // send mail
                            Mail::to($email)->send(new SubscriptionSuccessMail($details));
                            // log generate
                            Log::channel('sms-mail')->info('email : ' . $email . ', subject : ' . $subject . ', message : ' . $message . 'key : ' . $key . ', date : ' . date('d-m-Y'));
                            self::historyStore($ownerUserId, $email, $subject, $message, SMS_STATUS_DELIVERED);
                        } else {
                            throw new Exception('Email ' . $email . ' is not valid');
                        }
                    } catch (Exception $e) {
                        Log::channel('sms-mail')->info($e->getMessage());
                        self::historyStore($ownerUserId, $email, $subject, $message, SMS_STATUS_FAILED, $e->getMessage());
                    }
                }
                return 'success';
            } else {
                return __('No email found');
            }
        } else {
            return __('Smtp setting not enabled');
        }
    }

    public static function sendProductOrderSuccessMail($tenantUserId, $emails = [], $subject = null, $message = null, $title = null, $method = null, $status = null, $amount = 0, $items = [])
    {
        if (config('mail.status') == 1 && config('mail.mailers.smtp.username')) {
            if (count($emails)) {
                foreach ($emails as $key => $email) {
                    try {
                        if (filter_var($email, FILTER_VALIDATE_EMAIL)) {
                            $details['subject'] = $subject;
                            $details['message'] = $message;
                            $details['title'] = $title;
                            $details['method'] = $method;
                            $details['status'] = $status;
                            $details['amount'] = $amount;
                            $details['items'] = $items;
                            // send mail
                            Mail::to($email)->send(new ProductOrderSuccessMail($details));
                            // log generate
                            Log::channel('sms-mail')->info('email : ' . $email . ', subject : ' . $subject . ', message : ' . $message . 'key : ' . $key . ', date : ' . date('d-m-Y'));
                            self::historyStore($tenantUserId, $email, $subject, $message, SMS_STATUS_DELIVERED);
                        } else {
                            throw new Exception('Email ' . $email . ' is not valid');
                        }
                    } catch (Exception $e) {
                        Log::channel('sms-mail')->info($e->getMessage());
                        self::historyStore($tenantUserId, $email, $subject, $message, SMS_STATUS_FAILED, $e->getMessage());
                    }
                }
                return 'success';
            } else {
                return __('No email found');
            }
        } else {
            return __('Smtp setting not enabled');
        }
    }

    public static function sendRentPaymentSuccessMail($tenantUserId, $emails = [], $subject = null, $message = null, $title = null, $method = null, $status = null, $amount = 0, $invoiceNo = null, $month = null, $code = null, $invoiceId = null, array $invoiceIds = [])
    {
        if (config('mail.status') == 1 && config('mail.mailers.smtp.username')) {
            if (count($emails)) {
                foreach ($emails as $key => $email) {
                    try {
                        if (filter_var($email, FILTER_VALIDATE_EMAIL)) {
                            $details['subject']   = $subject;
                            $details['message']   = $message;
                            $details['title']     = $title;
                            $details['method']    = $method;
                            $details['status']    = $status;
                            $details['amount']    = $amount;
                            $details['invoiceNo'] = $invoiceNo;
                            $details['month']     = $month;
                            $details['code']      = $code;
                            $details['invoiceId'] = $invoiceId;
                            $details['invoiceIds'] = $invoiceIds; // one-PIN bundle: a PDF per month
                            // send mail
                            Mail::to($email)->send(new RentPaymentSuccessMail($details));
                            // log generate
                            Log::channel('sms-mail')->info('email : ' . $email . ', subject : ' . $subject . ', message : ' . $message . 'key : ' . $key . ', date : ' . date('d-m-Y'));
                            self::historyStore($tenantUserId, $email, $subject, $message, SMS_STATUS_DELIVERED);
                        } else {
                            throw new Exception('Email ' . $email . ' is not valid');
                        }
                    } catch (Exception $e) {
                        Log::channel('sms-mail')->info($e->getMessage());
                        self::historyStore($tenantUserId, $email, $subject, $message, SMS_STATUS_FAILED, $e->getMessage());
                    }
                }
                return 'success';
            } else {
                return __('No email found');
            }
        } else {
            return __('Smtp setting not enabled');
        }
    }

    public static function sendInvoiceMail($ownerUserId, $status, $emails = [], $subject = null, $message = null, $title = null, $amount = 0, $token=null, $dueDate = null, $month = null, $invoiceNo = null)
    {
        if (config('mail.status') == 1 && config('mail.mailers.smtp.username')) {
            if (count($emails)) {
                foreach ($emails as $key => $email) {
                    try {
                        if (filter_var($email, FILTER_VALIDATE_EMAIL)) {
                            $details['subject'] = $subject;
                            $details['message'] = $message;
                            $details['title'] = $title;
                            $details['amount'] = $amount;
                            $details['token'] = $token;
                            $details['dueDate'] = $dueDate;
                            $details['month'] = $month;
                            $details['invoiceNo'] = $invoiceNo;
                            $details['status'] = $status;
                            // send mail
                            Mail::to($email)->send(new InvoiceMail($details));
                            // log generate
                            Log::channel('sms-mail')->info('email : ' . $email . ', subject : ' . $subject . ', message : ' . $message . 'key : ' . $key . ', date : ' . date('d-m-Y'));
                            self::historyStore($ownerUserId, $email, $subject, $message, SMS_STATUS_DELIVERED);
                        } else {
                            throw new Exception('Email ' . $email . ' is not valid');
                        }
                    } catch (Exception $e) {
                        Log::channel('sms-mail')->info($e->getMessage());
                        self::historyStore($ownerUserId, $email, $subject, $message, SMS_STATUS_FAILED, $e->getMessage());
                    }
                }
                return 'success';
            } else {
                return __('No email found');
            }
        } else {
            return __('Smtp setting not enabled');
        }
    }

    public static function sendContactThankYouMail($emails = [], $subject = null, $message = null, $title = null)
    {
        if (config('mail.status') == 1 && config('mail.mailers.smtp.username')) {
            if (count($emails)) {
                foreach ($emails as $key => $email) {
                    try {
                        if (filter_var($email, FILTER_VALIDATE_EMAIL)) {
                            $details['subject'] = $subject;
                            $details['title'] = $title;
                            $details['message'] = $message;
                            // send mail
                            Mail::to($email)->send(new ThankYouMail($details));
                            // log generate
                            Log::channel('sms-mail')->info('email : ' . $email . ', subject : ' . $subject . ', message : ' . $message . 'key : ' . $key . ', date : ' . date('d-m-Y'));
                        } else {
                            throw new Exception('Email ' . $email . ' is not valid');
                        }
                    } catch (Exception $e) {
                        Log::channel('sms-mail')->info($e->getMessage());
                    }
                }
                return 'success';
            } else {
                return __('No email found');
            }
        } else {
            return __('Smtp setting not enabled');
        }
    }

    public static function sendCustomizeMail($emails, $subject, $content)
    {
        if (config('mail.status') == 1 && config('mail.mailers.smtp.username')) {
            if (count($emails)) {
                foreach ($emails as $key => $email) {
                    try {
                        if (filter_var($email, FILTER_VALIDATE_EMAIL)) {
                            $details['subject'] = $subject;
                            $details['content'] = $content;
                            // send mail
                            Mail::to($email)->send(new CustomizeMail($details));
                            // log generate
                            Log::channel('sms-mail')->info('email : ' . $email . ', subject : ' . $subject .  ', date : ' . date('d-m-Y'));
                        } else {
                            throw new Exception('Email ' . $email . ' is not valid');
                        }
                    } catch (Exception $e) {
                        Log::channel('sms-mail')->info($e->getMessage());
                    }
                }
                return 'success';
            } else {
                return __('No email found');
            }
        } else {
            return __('Smtp setting not enabled');
        }
    }

    public static function historyStore($ownerUserId, $email, $subject, $message, $status, $error = null)
    {
        $history = new MailHistory();
        $history->owner_user_id = $ownerUserId;
        $history->host = env('MAIL_HOST');
        $history->email = $email;
        $history->subject = $subject;
        $history->message = $message;
        $history->status = $status;
        $history->date = now();
        $history->error = $error;
        $history->save();
    }

    public static function sendSubscriptionReminderMail($ownerUserId, $emails = [], $subject = null, $message = null, $title = null, $subscription = null)
    {
        if (config('mail.status') == 1 && config('mail.mailers.smtp.username')) {

            if (count($emails)) {
                foreach ($emails as $email) {
                    try {
                        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
                            throw new Exception("Invalid email: {$email}");
                        }

                        $details = [
                            'subject' => $subject,
                            'title' => $title,
                            'message' => $message,
                            'subscription' => $subscription,
                        ];

                        Mail::to($email)->send(new SubscriptionReminderMail($details));

                        Log::channel('sms-mail')->info("Subscription reminder email sent to {$email}");

                        self::historyStore($ownerUserId, $email, $subject, $message, SMS_STATUS_DELIVERED);

                    } catch (Exception $e) {
                        Log::channel('sms-mail')->error($e->getMessage());
                        self::historyStore($ownerUserId, $email, $subject, $message, SMS_STATUS_FAILED, $e->getMessage());
                    }
                }

                return 'success';
            }

            return __('No email found');
        }

        return __('SMTP not enabled');
    }

}
