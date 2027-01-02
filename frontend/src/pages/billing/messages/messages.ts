// The messages to customers about their bills and payments (Phase 10C).
export const messageEvents = [
    'invoice.issued',
    'invoice.due_soon',
    'invoice.overdue',
    'payment.received',
] as const;
export const messageChannels = ['sms', 'email'] as const;
export type MessageEvent = (typeof messageEvents)[number];
export type MessageChannel = (typeof messageChannels)[number];

// A message as GET /api/v1/buildings/{building}/customer-messages lists it.
export interface CustomerMessage {
    id: number;
    event: MessageEvent;
    channel: MessageChannel;
    recipient: string;
    customer: string | null;
    invoice: { id: string; invoice_no: string } | null;
    payment: { id: string; payment_no: string } | null;
    subject: string | null;
    message: string;
    status: string;
    only_logged: boolean;
    created_at: string;
}

// The words in braces a text may use (SampleMessage in the API).
export type Placeholder =
    | 'vendor'
    | 'customer'
    | 'month'
    | 'due'
    | 'due_day'
    | 'total'
    | 'invoice'
    | 'amount'
    | 'day'
    | 'receipt';

// The text in use, as /api/v1/tenancy/message-texts gives it: the
// organization's own or the platform's, with a sample by placeholder.
export interface MessageText {
    event: MessageEvent;
    channel: MessageChannel;
    locale: 'bn' | 'en';
    subject: string | null;
    body: string;
    own: boolean;
    samples: Partial<Record<Placeholder, string>>;
}

export const messageTextsUrl = '/api/v1/tenancy/message-texts';
export const messageTextUrl = (text: MessageText): string =>
    `${messageTextsUrl}/${text.event}/${text.channel}/${text.locale}`;

const eventLabels = {
    'invoice.issued': 'message.event.invoice_issued',
    'invoice.due_soon': 'message.event.invoice_due_soon',
    'invoice.overdue': 'message.event.invoice_overdue',
    'payment.received': 'message.event.payment_received',
} as const;
export const eventLabel = (event: MessageEvent) => eventLabels[event];

// The text with its samples in place, as strtr() fills it on the server.
export function filled(text: string, samples: MessageText['samples']): string {
    return text.replace(
        /\{(\w+)\}/g,
        (whole, name: string) => samples[name as Placeholder] ?? whole,
    );
}

// What a provider charges: an SMS holds 160 plain letters, or 70 once it has
// one of another alphabet; a longer one is joined from parts of 153 or 67.
export function smsParts(text: string): number {
    const plain = /^[\n\r\x20-\x5f\x61-\x7e]*$/.test(text);
    // These take two places each.
    const length = plain
        ? text.length + (text.match(/[[\]\\^{}|~]/g)?.length ?? 0)
        : text.length;
    const [one, joined] = plain ? [160, 153] : [70, 67];
    return length <= one ? 1 : Math.ceil(length / joined);
}
