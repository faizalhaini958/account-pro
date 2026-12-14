import LegalPage, { LegalSection } from '@/Components/legal/LegalPage';

const sections: LegalSection[] = [
    {
        key: 'trial',
        title: 'Try Before You Pay',
        paragraphs: [
            'Every new Buku Kira account starts with a 14-day free trial. No payment details are needed to start. We encourage you to use the trial to set up your company, create invoices, test e-Invoice submission and check our reports before you subscribe.',
            'You can also keep using the Free plan for as long as you like, within its limits. Because you can try Buku Kira fully before paying, paid subscriptions are generally non-refundable, except as described below.',
        ],
    },
    {
        key: 'eligible',
        title: 'When We Give a Refund',
        paragraphs: ['We will refund you in full if:'],
        list: [
            'You were charged more than once for the same order (duplicate payment)',
            'Your payment was successful but your plan was not activated, and we cannot fix it within 3 business days of your report',
            'You were charged the wrong amount because of an error on our side',
            'You bought a yearly plan for the first time and ask for a refund within 7 days of payment',
            'A fault on our side made Buku Kira unavailable for more than 72 hours in a row during your paid period',
        ],
    },
    {
        key: 'notEligible',
        title: 'When We Do Not Give a Refund',
        list: [
            'Monthly subscriptions, after payment',
            'Yearly subscriptions, more than 7 days after the first payment, and all yearly renewals',
            'Time left in a billing period when you cancel. You keep access until the period ends.',
            'Time left on your old plan when you change to a different plan. The new plan starts on the day you pay, for a full month or year.',
            'Accounts suspended or ended because of a breach of our Terms of Use',
            'Not using the service, or forgetting to cancel',
            'Problems caused by LHDN MyInvois downtime, your bank, or other third-party services outside our control',
        ],
    },
    {
        key: 'renewals',
        title: 'Renewals and Cancellation',
        paragraphs: [
            'Buku Kira does not charge your card or bank account automatically. Each billing period is a separate payment that you make from your account. If you do not renew, nothing more is charged.',
            'If you renew the same plan before it ends, the new period is added to your current end date, so you do not lose any days.',
            'When you cancel, your plan stays active until the end of the period you paid for. After that, your account moves to the Free plan if your usage fits within its limits. If it does not, your companies become read-only until you renew or reduce your usage. Your data is not deleted when a plan ends.',
        ],
    },
    {
        key: 'request',
        title: 'How to Request a Refund',
        paragraphs: ['Email billing@bukukira.com from the email address on your account, with:'],
        list: [
            'Your account email address',
            'The payment reference or receipt number',
            'The date and amount of the payment',
            'The reason for your request, with screenshots if helpful',
        ],
        after: ['We will reply within 3 business days to tell you whether the refund is approved.'],
    },
    {
        key: 'processing',
        title: 'How Refunds Are Paid',
        paragraphs: [
            'Approved refunds are paid back to the original payment method through our payment processor, CHIP. Card refunds usually take 7 to 14 business days to appear on your statement. FPX online banking and e-wallet refunds are paid to the original bank account or wallet, usually within 7 to 14 business days. The exact timing depends on your bank.',
            'Refunds are made in Malaysian Ringgit (RM) for the amount you paid. We do not deduct processing fees from approved refunds.',
            'When a refund is approved, your plan ends on the date of the refund and your account moves to the Free plan or read-only access, as described in section 4. If you need an e-Invoice adjustment for the original payment, we will issue a refund note.',
        ],
    },
    {
        key: 'customerPayments',
        title: 'Payments to Businesses That Use Buku Kira',
        paragraphs: [
            'Businesses use Buku Kira to send invoices that their customers can pay online. Those payments go directly to the business\'s own payment account, not to Buku Kira. If you paid an invoice from a business that uses Buku Kira, please contact that business about any refund. Buku Kira cannot reverse or refund these payments.',
        ],
    },
    {
        key: 'chargebacks',
        title: 'Chargebacks',
        paragraphs: [
            'Please contact us before you raise a dispute or chargeback with your bank. Most billing problems can be fixed quickly. While a chargeback is open, we may put your subscription on hold.',
        ],
    },
    {
        key: 'changes',
        title: 'Changes to This Policy',
        paragraphs: [
            'We may update this Refund Policy from time to time. The version on this page when you made your payment applies to that payment. If we make significant changes, we will tell you by email or in the app.',
        ],
    },
    {
        key: 'contact',
        title: 'Contact Us',
        paragraphs: [
            'For billing and refund questions, email billing@bukukira.com. For anything else, email support@bukukira.com. We answer on Malaysian business days, Monday to Friday, 9:00 am to 6:00 pm (MYT), except public holidays.',
        ],
    },
];

export default function RefundPolicy() {
    return (
        <LegalPage
            ns="refund"
            title="Refund Policy"
            lastUpdated="Last updated: December 14, 2026"
            intro={[
                'This Refund Policy explains when you can get a refund for a Buku Kira subscription and how to ask for one. It applies to all paid plans (Basic, Professional and Enterprise), whether billed monthly or yearly. It forms part of our Terms of Use.',
            ]}
            sections={sections}
        />
    );
}
