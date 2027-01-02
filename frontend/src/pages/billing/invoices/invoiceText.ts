import { computed } from 'vue';
import { useLocale } from '@/composables/useLocale';
import { formatDate, formatMoney, formatNumber } from '@/lib/format';
import { dayIn } from '../../meters/meters';
import {
    amountUsed,
    dayRange,
    type InvoiceLine,
    type PrintedInvoice,
} from '../billing';

/** What a printed bill says, in words: the sheet and its three copies show the same. */
export function useInvoiceText(
    props: Readonly<{ bill: PrintedInvoice; timezone: string }>,
) {
    const { t, locale } = useLocale();

    const taken = computed(() =>
        (
            [
                ['invoice.credited', props.bill.credited],
                ['account.paid', props.bill.paid],
                ['invoice.written_off', props.bill.written_off],
            ] as const
        ).filter(([, amount]) => Number(amount ?? 0) > 0),
    );
    const money = (value: string): string =>
        formatMoney(Number(value), locale.value, props.bill.currency);
    // A moment as its day at the building.
    const day = (moment: string | null): string =>
        moment
            ? formatDate(dayIn(props.timezone, moment), locale.value, true)
            : '–';

    const dates = computed(() => [
        [
            t('module.period'),
            dayRange(props.bill.starts_on, props.bill.ends_on, locale.value),
        ],
        [t('invoice.issue_date'), day(props.bill.issued_at)],
        [t('dashboard.due'), day(props.bill.due_at)],
    ]);
    const reading = computed(() => [
        [t('meters.number'), props.bill.meter_number ?? '–'],
        ...(
            [
                ['readings.previous', props.bill.previous_reading],
                ['readings.current', props.bill.current_reading],
            ] as const
        ).map(([label, value]) => [
            t(label),
            value === null ? '–' : formatNumber(Number(value), locale.value),
        ]),
        [
            t('invoice.used'),
            amountUsed(props.bill.consumption, props.bill.unit, locale.value),
        ],
    ]);
    const installmentText = (
        part: NonNullable<InvoiceLine['installment']>,
    ): string =>
        t('installation.line')
            .replace('{no}', formatNumber(part.no, locale.value))
            .replace('{of}', formatNumber(part.of, locale.value))
            .replace('{day}', formatDate(part.due_on, locale.value, true))
            .replace('{agreement}', part.agreement_no);
    const quantity = (line: InvoiceLine): string =>
        amountUsed(
            line.quantity,
            line.unit === 'm3' ? 'm3' : null,
            locale.value,
        );
    // The company since the line's first day by its name alone, a later one
    // with its day.
    const supplierText = (
        from: string,
        suppliers: NonNullable<InvoiceLine['suppliers']>,
    ): string[] =>
        suppliers.map((supplier) =>
            supplier.from > from
                ? t('invoice.supplier_since')
                      .replace('{name}', supplier.name)
                      .replace('{day}', formatDate(supplier.from, locale.value))
                : supplier.name,
        );
    // The days with the gas company, the corrected bill or the installment a line is about.
    const lineNote = (line: InvoiceLine): string => {
        if (line.from && line.to) {
            return [
                dayRange(line.from, line.to, locale.value),
                ...supplierText(line.from, line.suppliers ?? []),
            ].join(' · ');
        }
        if (line.corrects) {
            const { invoice_no, starts_on, ends_on } = line.corrects;
            return t('difference.corrects')
                .replace('{invoice}', invoice_no)
                .replace('{days}', dayRange(starts_on, ends_on, locale.value));
        }
        return line.installment ? installmentText(line.installment) : '';
    };

    return { money, taken, dates, reading, quantity, lineNote };
}
