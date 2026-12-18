<?php

const ACTIVE = 1;
const DEACTIVATE = 0;
// User Role Type
const USER_ROLE_OWNER = 1;
const USER_ROLE_TENANT = 2;
const USER_ROLE_MAINTAINER = 3;
const USER_ROLE_ADMIN = 4;
const USER_ROLE_AFFILIATE = 5;
const USER_ROLE_FINANCE_PARTNER = 6; // Centresidence finance partner (marketplace lender)

// Gateway
const GATEWAY_MODE_LIVE = 1;
const GATEWAY_MODE_SANDBOX = 2;

// User Status
const USER_STATUS_INACTIVE = 0;
const USER_STATUS_ACTIVE = 1;
const USER_STATUS_DELETED = 2;
const USER_STATUS_UNVERIFIED = 3;

const OWNER_STATUS_ACTIVE = 1;
const OWNER_STATUS_INACTIVE = 0;

const KYC_STATUS_ACCEPTED = 1;
const KYC_STATUS_PENDING = 2;
const KYC_STATUS_REJECTED = 3;

// Order payment status
const ORDER_PAYMENT_STATUS_PENDING = 0;
const ORDER_PAYMENT_STATUS_PAID = 1;
const ORDER_PAYMENT_STATUS_CANCELLED = 2;

// Order status
const ORDER_STATUS_PENDING = 0;
const ORDER_STATUS_COMPLETED = 1;
const ORDER_STATUS_CANCELLED = 2;

//Product Order payment status
const PRODUCT_ORDER_STATUS_PENDING = 0;
const PRODUCT_ORDER_STATUS_PAID = 1;
const PRODUCT_ORDER_STATUS_CANCELLED = 2;
const PRODUCT_ORDER_STATUS_REFUND_PENDING = 3;

// Marketplace fulfilment (dispatch) lifecycle — product_orders.fulfilment_status
const FULFILMENT_NONE = 0;       // paid, awaiting dispatch
const FULFILMENT_DISPATCHED = 1; // out for delivery / with the caretaker
const FULFILMENT_DELIVERED = 2;  // handed to the tenant

// Marketplace escrow (settlement) — product_orders.settlement_status. The platform HOLDS
// a paid order's proceeds until DELIVERED, then RELEASES the net to the owner's wallet.
const SETTLEMENT_STATUS_HELD     = 'held';     // paid, platform holds; owner not yet credited
const SETTLEMENT_STATUS_RELEASED = 'released'; // delivered, owner credited
const SETTLEMENT_STATUS_REFUNDED = 'refunded'; // buyer refunded; no owner credit stands

// Marketplace refund — product_orders.refund_status. Money only leaves on ADMIN green-light.
const REFUND_STATUS_REQUESTED  = 'requested';  // awaiting admin approval
const REFUND_STATUS_PROCESSING = 'processing'; // B2C to the buyer in flight
const REFUND_STATUS_REFUNDED   = 'refunded';   // buyer paid back (B2C confirmed)
const REFUND_STATUS_FAILED     = 'failed';     // B2C failed — admin can retry

const DURATION_TYPE_MONTHLY = 1;
const DURATION_TYPE_YEARLY = 2;

CONST MPESA_REQUEST_CANCELLED = 'Request cancelled by user';
CONST MPESA_REQUEST_TIMEOUT ='DS timeout user cannot be reached';

//Property
const PROPERTY_TYPE_OWN = 1;
const PROPERTY_TYPE_LEASE = 2;
const PROPERTY_UNIT_TYPE_SINGLE = 1;
const PROPERTY_UNIT_TYPE_MULTIPLE = 2;

// Property Amenity
const PROPERTY_AMENITY_FIRE_SECURITY = 1;
const PROPERTY_AMENITY_ELECTRICITY = 2;
const PROPERTY_AMENITY_CINEMA = 3;
const PROPERTY_AMENITY_GARAGE = 4;
const PROPERTY_AMENITY_SWIMMING_POOL = 5;
const PROPERTY_AMENITY_SECURITY = 6;
const PROPERTY_AMENITY_ECO_FRIENDLY_ENERGY = 7;
const PROPERTY_AMENITY_WI_FI = 8;
const PROPERTY_AMENITY_PARKING = 9;
const PROPERTY_AMENITY_BALCONY = 10;
const PROPERTY_AMENITY_GARDEN = 11;
const PROPERTY_AMENITY_LAUNDRY_ROOM = 12;
const PROPERTY_AMENITY_AIR_CONDITIONING = 13;
const PROPERTY_AMENITY_CENTRAL_HEATING = 14;
const PROPERTY_AMENITY_FITNESS_CENTER = 15;
const PROPERTY_AMENITY_SPA = 16;

// property advantage
const PROPERTY_ADVANTAGE_PETS_ALLOWED = 1;

//Property Unit
const PROPERTY_UNIT_RENT_TYPE_MONTHLY = 1;
const PROPERTY_UNIT_RENT_TYPE_YEARLY = 2;
const PROPERTY_UNIT_RENT_TYPE_CUSTOM = 3;

const LISTING_STATUS_ACTIVE = 1;
const LISTING_STATUS_DEACTIVATE = 2;
const LISTING_STATUS_CLOSED = 3;

const LISTING_CARD_TYPE_ONE = 1;

const LISTING_CONTACT_STATUS_PENDING = 1;
const LISTING_CONTACT_STATUS_VIEWED = 2;
const LISTING_CONTACT_STATUS_MAILED = 3;

const PROPERTY_STATUS_ACTIVE = 1;
const PROPERTY_STATUS_DEACTIVATE = 2;

const SEND_EMAIL_STATUS_ACTIVE = 1;
const SEND_EMAIL_STATUS_DEACTIVATE = 0;

const REMAINDER_STATUS_ACTIVE = 1;
const REMAINDER_STATUS_DEACTIVATE = 0;

const REMAINDER_EVERYDAY_STATUS_ACTIVE = 1;
const REMAINDER_EVERYDAY_STATUS_DEACTIVATE = 0;

const SUBSCRIPTION_REMAINDER_STATUS_ACTIVE = 1;
const SUBSCRIPTION_REMAINDER_STATUS_DEACTIVATE = 0;

const SUBSCRIPTION_REMAINDER_EVERYDAY_STATUS_ACTIVE = 1;
const SUBSCRIPTION_REMAINDER_EVERYDAY_STATUS_DEACTIVATE = 0;

const EMAIL_VERIFICATION_STATUS_ACTIVE = 1;
const EMAIL_VERIFICATION_STATUS_DEACTIVATE = 0;

//Message
const SOMETHING_WENT_WRONG = "Something went wrong! Please try again after a few minutes. If the problem persists, contact the System Admin.";
const CREATED_SUCCESSFULLY = "Created Successfully";
const APPLICATION_SENT_SUCCESSFULLY = "Application sent Successfully";
const UPDATED_SUCCESSFULLY = "Updated Successfully";
const STATUS_UPDATED_SUCCESSFULLY = "Status Updated Successfully";
const DELETED_SUCCESSFULLY = "Deleted Successfully";
const UPLOADED_SUCCESSFULLY = "Uploaded Successfully";
const DATA_FETCH_SUCCESSFULLY = "Data Fetch Successfully";
const SENT_SUCCESSFULLY = "Sent Successfully";
const PAY_SUCCESSFULLY = "Pay Successfully";
const REPLIED_SUCCESSFULLY = "Replied Successfully";
const VALIDATION_ERRORS = "Validation Errors";
const VERIFY_YOUR_EMAIL = "Verify Your Email";
const EMAIL_VERIFIED_SUCCESSFULLY = "Email Verified Successfully";
const LOGIN_SUCCESSFUL = "Login Successful";
const CANCELED_SUCCESSFULLY = "Canceled Successfully!";
const ASSIGNED_SUCCESSFULLY = "Assigned Successfully!";


// Property Step Active Class
const PROPERTY_INFORMATION_ACTIVE_CLASS = 1;
const LOCATION_ACTIVE_CLASS = 2;
const UNIT_ACTIVE_CLASS = 3;
const RENT_CHARGE_ACTIVE_CLASS = 4;
const IMAGE_ACTIVE_CLASS = 5;

//Expense
const EXPENSE_RESPONSIBILITY_TENANT = 1;
const EXPENSE_RESPONSIBILITY_OWNER = 2;

const FORM_STEP_ONE = 1;
const FORM_STEP_TWO = 2;
const FORM_STEP_THREE = 3;

const TENANT_STATUS_ACTIVE = 1;
const TENANT_STATUS_INACTIVE = 2;
const TENANT_STATUS_DRAFT = 3;
const TENANT_STATUS_CLOSE = 4;

const AFFILIATE_STATUS_ACTIVE = 1;
const AFFILIATE_STATUS_INACTIVE = 2;
const AFFILIATE_STATUS_DRAFT = 3;
const AFFILIATE_STATUS_CLOSE = 4;

const HOUSE_HUNT_APPLICATION_ACCEPTED = 1;
const HOUSE_HUNT_APPLICATION_PENDING = 2;
const HOUSE_HUNT_APPLICATION_REJECTED = 3;
// Approved, DRAFT tenancy created, agreement sent — activates when the tenant signs.
const HOUSE_HUNT_APPLICATION_AWAITING_SIGNATURE = 4;
// Signed (or no agreement required), move-in invoice raised — activates when it is PAID.
const HOUSE_HUNT_APPLICATION_AWAITING_PAYMENT = 5;

const RENT_TYPE_MONTHLY = 1;
const RENT_TYPE_YEARLY = 2;
const RENT_TYPE_CUSTOM = 3;
//Invoice
const INVOICE_STATUS_PENDING = 0;
const INVOICE_STATUS_PAID = 1;
const INVOICE_STATUS_OVER_DUE = 2;

const INVOICE_RECURRING_TYPE_MONTHLY = 1;
const INVOICE_RECURRING_TYPE_YEARLY = 2;
const INVOICE_RECURRING_TYPE_CUSTOM = 3;

const NOTICE_STATUS_VIEW = 1;
const NOTICE_STATUS_PENDING = 0;

const NOTIFICATION_TYPE_MULTIPLE = 1;
const NOTIFICATION_TYPE_SINGLE = 2;

const MAINTENANCE_REQUEST_STATUS_COMPLETE = 1;
const MAINTENANCE_REQUEST_STATUS_INPROGRESS = 2;
const MAINTENANCE_REQUEST_STATUS_PENDING = 3;

const TICKET_STATUS_OPEN = 1;
const TICKET_STATUS_INPROGRESS = 2;
const TICKET_STATUS_CLOSE = 3;
const TICKET_STATUS_REOPEN = 4;
const TICKET_STATUS_RESOLVED = 5;

const TAX_TYPE_FIXED = 0;
const TAX_TYPE_PERCENTAGE = 1;

const TYPE_FIXED = 0;
const TYPE_PERCENTAGE = 1;

//Gateway Name
const PAYPAL = 'paypal';
const STRIPE = 'stripe';
const RAZORPAY = 'razorpay';
const INSTAMOJO = 'instamojo';
const MOLLIE = 'mollie';
const PAYSTACK = 'paystack';
const SSLCOMMERZ = 'sslcommerz';
const MERCADOPAGO = 'mercadopago';
const FLUTTERWAVE = 'flutterwave';
const BANK = 'bank';
const WALLET = 'wallet';
const MPESA = 'mpesa';

// email templates
const EMAIL_TEMPLATE_CUSTOM = 1;
const EMAIL_TEMPLATE_INVOICE = 2;
const EMAIL_TEMPLATE_REMINDER = 3;
const EMAIL_TEMPLATE_SIGN_UP = 4;
const EMAIL_TEMPLATE_SUBSCRIPTION_SUCCESS = 5;
const EMAIL_TEMPLATE_THANK_YOU = 6;
const EMAIL_TEMPLATE_EMAIL_VERIFY = 7;
const EMAIL_TEMPLATE_WELCOME = 8;
const EMAIL_TEMPLATE_LISTING_REPLY = 9;
const EMAIL_TEMPLATE_LISTING_CONTACT = 10;
const EMAIL_TEMPLATE_SUBSCRIPTION_REMINDER= 11;
const EMAIL_TEMPLATE_APPLICATION_REJECTED = 12;
const EMAIL_TEMPLATE_TENANT_ASSIGNED = 13;


// target audience
const TARGET_AUDIENCE_PROPERTY = 1;
const TARGET_AUDIENCE_USER = 2;
const TARGET_AUDIENCE_CUSTOM = 3;

// history status
const SMS_STATUS_DELIVERED = 1;
const SMS_STATUS_PENDING = 2;
const SMS_STATUS_FAILED = 3;

const MAIL_STATUS_DELIVERED = 1;
const MAIL_STATUS_PENDING = 2;
const MAIL_STATUS_FAILED = 3;

// user type
const USER_TYPE_TENANT = 1;
const USER_TYPE_MAINTAINER = 2;

// package rules
const RULES_MAINTAINER = 1;
const RULES_PROPERTY = 2;
const RULES_TENANT = 3;
const RULES_INVOICE = 4;
const RULES_AUTO_INVOICE = 5;
const RULES_PLAN_REMAINING_DAYS = 6;
const RULES_UNIT = 7;

const PACKAGE_DURATION_TYPE_MONTHLY = 1;
const PACKAGE_DURATION_TYPE_YEARLY = 2;

const PACKAGE_TYPE_DEFAULT = 0;
const PACKAGE_TYPE_PROPERTY = 1;
const PACKAGE_TYPE_UNIT = 2;
const PACKAGE_TYPE_TENANT = 3;

const NEW_CLIENT = 1;
const RECURRING_CLIENT = 2;

const AFFILIATE_WITHDRAWAL_PENDING = 0;
const AFFILIATE_WITHDRAWAL_APPROVED = 1;
const AFFILIATE_WITHDRAWAL_REJECTED = 2;
// B2C payout accepted by Daraja, awaiting async settlement confirmation on the
// ResultURL. Money is in-flight — reserved like PENDING/APPROVED, not yet delivered.
const AFFILIATE_WITHDRAWAL_PROCESSING = 3;
// B2C payout confirmed FAILED by Daraja (or timed out). Money never left, so the
// reservation is released and the affiliate's balance is restored automatically.
const AFFILIATE_WITHDRAWAL_FAILED = 4;

const AFFILIATE_COMMISSION_SOURCE_SUBSCRIPTION = 'subscription';
const AFFILIATE_COMMISSION_SOURCE_RENT         = 'rent';
const AFFILIATE_COMMISSION_SOURCE_MARKETPLACE  = 'marketplace';
// Usage lines added 2026-09-13 — the affiliate shares a first-time/recurring cut of
// OUR take on each event (screening credit, agreement credit, gas token commission,
// financing origination fee). Gas ONLY on tokens (water/other infra rides the rent line).
const AFFILIATE_COMMISSION_SOURCE_SCREENING    = 'screening';
const AFFILIATE_COMMISSION_SOURCE_AGREEMENT    = 'agreement';
const AFFILIATE_COMMISSION_SOURCE_GAS_TOKEN    = 'gas_token';
const AFFILIATE_COMMISSION_SOURCE_FINANCING    = 'financing';
// Team program (2026-12-18): a team lead's override on a DIRECT recruit's commission — paid by
// the platform ON TOP of the recruit's full commission (never deducted from it), one level only.
const AFFILIATE_COMMISSION_SOURCE_TEAM_OVERRIDE = 'team_override';