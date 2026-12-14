import LegalPage, { LegalSection } from '@/Components/legal/LegalPage';

const sections: LegalSection[] = [
    {
        key: 'digital',
        title: 'Digital Service Only',
        paragraphs: [
            'Buku Kira is cloud accounting software that you use in your web browser. We do not sell or ship any physical products. There is nothing to post, no courier and no delivery fee. Everything you buy from us is delivered online to your Buku Kira account.',
        ],
    },
    {
        key: 'how',
        title: 'How Your Subscription Is Delivered',
        list: [
            'Free trial: available as soon as you register and verify your email address. Every new account gets a 14-day trial.',
            'Paid plans: activated on your account as soon as our payment processor, CHIP, confirms your payment. This usually takes a few minutes.',
            'Renewals: the new period is added to your account straight away. If you renew the same plan before it ends, the new period starts on your current end date.',
            'Plan upgrades: the new plan\'s features and limits apply as soon as payment is confirmed.',
        ],
        after: [
            'You can check your current plan, its end date and your payment history on your Profile page.',
        ],
    },
    {
        key: 'confirmation',
        title: 'Payment Confirmation and Receipts',
        paragraphs: [
            'After a successful payment, you are taken back to Buku Kira and your plan is shown as active. We also send a receipt to your account email address. You can also download receipts at any time from your Profile page.',
        ],
    },
    {
        key: 'delays',
        title: 'Delays',
        paragraphs: ['Activation is usually immediate, but it may be delayed if:'],
        list: [
            'Your bank still shows the payment as pending. This sometimes happens with FPX online banking.',
            'The payment failed or was cancelled before it finished',
            'We are carrying out scheduled maintenance. We announce this in advance where possible.',
        ],
        after: [
            'If your plan is not active within 24 hours of a successful payment, email billing@bukukira.com with your payment reference. We will activate your plan or refund you in full, as set out in our Refund Policy.',
        ],
    },
    {
        key: 'area',
        title: 'Service Area and Currency',
        paragraphs: [
            'Buku Kira is built for businesses in Malaysia, including LHDN e-Invoice (MyInvois) and SST requirements. All prices are in Malaysian Ringgit (RM). You can use the service from anywhere with an internet connection, but our compliance features follow Malaysian rules.',
        ],
    },
    {
        key: 'documents',
        title: 'Documents You Send to Your Customers',
        paragraphs: [
            'Invoices, quotations, receipts and statements that you send through Buku Kira reach your customers by email or by a secure share link. We send them as soon as you click send. Whether an email arrives depends on the recipient\'s email provider, so please check that your customers\' email addresses are correct. You can always copy the share link or download a PDF and send it yourself.',
        ],
    },
    {
        key: 'access',
        title: 'Account Access',
        paragraphs: [
            'Your subscription is linked to your Buku Kira user account and covers the companies you manage under it, up to your plan\'s limits. If you cannot sign in, use "Forgot password" on the login page or contact support@bukukira.com.',
        ],
    },
    {
        key: 'changes',
        title: 'Changes to This Policy',
        paragraphs: [
            'We may update this policy from time to time. The latest version is always on this page, with its date at the top.',
        ],
    },
    {
        key: 'contact',
        title: 'Contact Us',
        paragraphs: [
            'Email support@bukukira.com, or billing@bukukira.com for payment questions. We answer on Malaysian business days, Monday to Friday, 9:00 am to 6:00 pm (MYT), except public holidays.',
        ],
    },
];

export default function ShippingPolicy() {
    return (
        <LegalPage
            ns="shipping"
            title="Shipping & Delivery Policy"
            lastUpdated="Last updated: December 14, 2026"
            intro={[
                'This policy explains how Buku Kira delivers what you buy from us. Buku Kira is an online subscription service, so nothing is shipped physically. Your plan is delivered to your account online.',
            ]}
            sections={sections}
        />
    );
}
