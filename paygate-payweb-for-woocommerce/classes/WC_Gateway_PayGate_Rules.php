<?php
/*
 * Released under the GNU General Public License
 */

/**
 * Checksum validation and order-status decisions for PayWeb responses.
 *
 * Kept free of WordPress and WooCommerce calls so that every rule can be unit tested.
 * The handlers in WC_Gateway_PayGate_Portal, the cron and the admin query action ask
 * this class what to do, and then do it.
 */
class WC_Gateway_PayGate_Rules
{
    /** PayWeb TRANSACTION_STATUS values. */
    const STATUS_NOT_DONE  = 0;
    const STATUS_APPROVED  = 1;
    const STATUS_DECLINED  = 2;
    const STATUS_CANCELLED = 3;
    const STATUS_USER_CANCELLED = 4;
    const STATUS_RECEIVED_BY_PAYGATE = 5;
    const STATUS_SETTLEMENT_VOIDED = 7;

    /** Decisions returned by decide() and decideAcross(). */
    const COMPLETE = 'complete';
    const FAIL     = 'fail';
    const LEAVE    = 'leave';

    /** Order meta holding every pay request started for the order (ADO #1614). */
    const PAY_REQUESTS_META = '_paygate_pay_requests';

    /**
     * How long a pay request may be reused on a re-render of the pay page.
     *
     * PayGate does not document how long a pay request stays usable. On wpcycling.com,
     * 6,134 of 6,140 payments between 2021 and 2026 completed within 30 minutes of their
     * pay request being started, and 6,110 within 15. None completed between 30 and 60.
     * Fifteen minutes keeps reuse well inside what has been seen to work; past it a new
     * pay request is started, which is what every render did before.
     */
    const REUSE_MAX_AGE_SECONDS = 900;

    /**
     * Notify fields in the order PayGate documents them. The checksum is the MD5 of the
     * values present, in this order, followed by the encryption key.
     */
    const NOTIFY_FIELD_ORDER = [
        'PAYGATE_ID',
        'PAY_REQUEST_ID',
        'REFERENCE',
        'TRANSACTION_STATUS',
        'RESULT_CODE',
        'AUTH_CODE',
        'CURRENCY',
        'AMOUNT',
        'RESULT_DESC',
        'TRANSACTION_ID',
        'RISK_INDICATOR',
        'PAY_METHOD',
        'PAY_METHOD_DETAIL',
        'USER1',
        'USER2',
        'USER3',
        'VAULT_ID',
        'PAYVAULT_DATA_1',
        'PAYVAULT_DATA_2',
    ];

    /**
     * Validate the checksum of a notify payload.
     *
     * $data must hold the values exactly as PayGate sent them: unslashed, not escaped or
     * sanitised. Escaping changes a value and so breaks a genuine checksum.
     *
     * The documented field order is tried first. The order of arrival is tried as well,
     * because the vendor gateway has always validated that way, and any field PayGate adds
     * later would otherwise fail every notify. Both variants also try an AUTH_CODE of
     * "null" as empty, which the vendor gateway did. Every variant still needs the key.
     */
    public static function isValidNotifyChecksum(array $data, string $encryptionKey): bool
    {
        if (!isset($data['CHECKSUM']) || !is_string($data['CHECKSUM']) || $encryptionKey === '') {
            return false;
        }
        $expected = strtolower($data['CHECKSUM']);

        $documented = [];
        foreach (self::NOTIFY_FIELD_ORDER as $field) {
            if (array_key_exists($field, $data)) {
                $documented[$field] = $data[$field];
            }
        }
        foreach ($data as $field => $value) {
            if ($field !== 'CHECKSUM' && !array_key_exists($field, $documented)) {
                $documented[$field] = $value;
            }
        }

        $arrival = $data;
        unset($arrival['CHECKSUM']);

        foreach ([$documented, $arrival] as $fields) {
            foreach ([false, true] as $nullAuthCodeIsEmpty) {
                if (hash_equals($expected, self::checksum($fields, $encryptionKey, $nullAuthCodeIsEmpty))) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Validate the checksum PayGate posts back with the browser redirect.
     * Source: PAYGATE_ID . PAY_REQUEST_ID . TRANSACTION_STATUS . REFERENCE . key.
     */
    public static function isValidRedirectChecksum(
        string $paygateId,
        string $payRequestId,
        string $transactionStatus,
        string $reference,
        string $checksum,
        string $encryptionKey
    ): bool {
        if ($checksum === '' || $encryptionKey === '') {
            return false;
        }

        return hash_equals(
            md5($paygateId . $payRequestId . $transactionStatus . $reference . $encryptionKey),
            strtolower($checksum)
        );
    }

    /**
     * What a PayWeb status may do to an order.
     *
     * A paid order is never moved: not to Failed, Pending or Cancelled, and not completed
     * a second time. An unpaid order is completed on approval, failed on decline or
     * cancellation, and otherwise left as it is.
     *
     * @param bool $orderIsPaid       WC_Order::is_paid()
     * @param int|string|null $status TRANSACTION_STATUS from an authenticated source
     */
    public static function decide(bool $orderIsPaid, $status): string
    {
        if ($orderIsPaid) {
            return self::LEAVE;
        }

        if (!is_numeric($status)) {
            return self::LEAVE;
        }

        switch ((int)$status) {
            case self::STATUS_APPROVED:
                return self::COMPLETE;
            case self::STATUS_DECLINED:
            case self::STATUS_CANCELLED:
            case self::STATUS_USER_CANCELLED:
                return self::FAIL;
            default:
                return self::LEAVE;
        }
    }

    /**
     * Raw request values for checksum validation and logging: WordPress adds slashes to
     * $_POST (wp_magic_quotes), so they are removed here; nothing else is changed.
     * Non-scalar values are dropped, since PayGate never sends them.
     */
    public static function rawFields(array $input): array
    {
        $result = [];
        foreach ($input as $key => $value) {
            if (is_scalar($value)) {
                $result[(string)$key] = stripslashes((string)$value);
            }
        }

        return $result;
    }

    private static function checksum(array $fields, string $encryptionKey, bool $nullAuthCodeIsEmpty): string
    {
        $source = '';
        foreach ($fields as $field => $value) {
            if ($nullAuthCodeIsEmpty && $field === 'AUTH_CODE' && $value === 'null') {
                continue;
            }
            $source .= (string)$value;
        }

        return md5($source . $encryptionKey);
    }

    /**
     * Record a pay request just started for an order. Kept with the amount and reference it
     * was started for, and when, so that a later render can tell whether it still fits.
     *
     * @param mixed $recorded the order's current PAY_REQUESTS_META value
     * @param array $initiateResponse the parsed initiate response (PAYGATE_ID, PAY_REQUEST_ID, REFERENCE, CHECKSUM)
     * @param string $choices a fingerprint of the buyer's payment method and saved-card choices
     * @return list<array{id: string, amount: string, reference: string, at: int, response: array, choices: string}>
     */
    public static function recordPayRequest($recorded, array $initiateResponse, string $amount, string $reference, int $now, string $choices = ''): array
    {
        $list   = self::recordedList($recorded);
        $list[] = [
            'id'        => (string)($initiateResponse['PAY_REQUEST_ID'] ?? ''),
            'amount'    => $amount,
            'reference' => $reference,
            'at'        => $now,
            'response'  => $initiateResponse,
            'choices'   => $choices,
        ];

        return $list;
    }

    /**
     * The pay request a re-render of the pay page may reuse, or null when a new one is needed.
     *
     * Only the latest one is a candidate, and only while it was started for the same amount,
     * reference and payment choices and is younger than REUSE_MAX_AGE_SECONDS. The choices
     * (payment method, saved card, whether to save the card) are sent to PayGate when the pay
     * request starts, so a buyer who goes back and picks another needs a new one. Whether PayGate still regards
     * it as open is for the caller to ask PayWeb; this says only whether it is worth asking.
     *
     * @param mixed $recorded the order's PAY_REQUESTS_META value
     */
    /**
     * Whether a PayWeb query answer means the pay request is still open: no card has been
     * submitted on it yet (ADO #1614).
     *
     * PayWeb gives that answer two ways. TRANSACTION_STATUS 0 ("not done") is what it reports
     * once a transaction exists. A pay request on which no card has been entered has no
     * transaction yet, and the query answers ERROR=NO_TRANS_DATA with no status at all. That is
     * the common case on the pay page, a buyer who reached PayGate and came back without paying;
     * measured on the test terminal, such a pay request answers NO_TRANS_DATA before and after
     * its payment page is shown, and PayGate shows the page again for it. Any other error, or no
     * answer, is not an open pay request.
     *
     * @param mixed $answer the parsed query response
     */
    public static function isOpenPayRequest($answer): bool
    {
        if (!is_array($answer)) {
            return false;
        }
        $status = $answer['TRANSACTION_STATUS'] ?? null;
        if (is_numeric($status)) {
            return (int)$status === self::STATUS_NOT_DONE;
        }
        if ($status !== null && $status !== '') {
            return false;
        }

        return ($answer['ERROR'] ?? null) === 'NO_TRANS_DATA';
    }

    public static function reusablePayRequest($recorded, string $amount, string $reference, int $now, string $choices = ''): ?array
    {
        $list = self::recordedList($recorded);
        if ($list === []) {
            return null;
        }
        $latest = $list[count($list) - 1];
        if ($latest['id'] === '' || empty($latest['response'])) {
            return null;
        }
        if ($latest['amount'] !== $amount || $latest['reference'] !== $reference || $latest['choices'] !== $choices) {
            return null;
        }
        $age = $now - (int)$latest['at'];
        if ($age < 0 || $age > self::REUSE_MAX_AGE_SECONDS) {
            return null;
        }

        return $latest;
    }

    /**
     * Every pay request id known for an order, newest first, without repeats: those recorded in
     * order meta, then those named in "Pay Request Id:" order notes, which is all an order
     * started before ADO #1614 has.
     *
     * @param mixed $recorded the order's PAY_REQUESTS_META value
     * @param iterable<string> $noteTexts the order's note texts, in any order
     * @return list<string>
     */
    public static function payRequestIds($recorded, iterable $noteTexts): array
    {
        $ids = [];
        foreach (array_reverse(self::recordedList($recorded)) as $entry) {
            $ids[] = $entry['id'];
        }
        foreach ($noteTexts as $text) {
            if (strpos((string)$text, 'Pay Request Id:') !== false
                && preg_match('/Pay Request Id: ([\dA-Z\-]+)/', (string)$text, $match)) {
                $ids[] = $match[1];
            }
        }

        return array_values(array_unique(array_filter($ids, static fn($id) => $id !== '')));
    }

    /**
     * What the PayWeb answers for every pay request of one order may do to it (ADO #1614).
     *
     * The order is completed with whichever pay request was approved. It is failed only when
     * every pay request has a definite unsuccessful answer: declined, cancelled or cancelled by
     * the buyer. Anything else, including "not done" while the buyer is still on the PayGate
     * page and a query that gave no answer, leaves it as it is. A paid order is never moved.
     *
     * $knownIds are the pay request ids the order holds when the decision is taken, read again
     * after the queries ran. A pay request started while they ran has no answer here, so the
     * order is not failed: the next sweep asks about it too.
     *
     * @param list<array{payRequestId: string, status: mixed, transactionId?: string}> $answers
     * @param list<string>|null $knownIds every pay request id the order holds now; null skips the check
     * @return array{action: string, payRequestId?: string, transactionId?: string}
     */
    public static function decideAcross(bool $orderIsPaid, array $answers, ?array $knownIds = null): array
    {
        if ($orderIsPaid || $answers === []) {
            return ['action' => self::LEAVE];
        }

        foreach ($answers as $answer) {
            if (is_numeric($answer['status'] ?? null) && (int)$answer['status'] === self::STATUS_APPROVED) {
                return [
                    'action'        => self::COMPLETE,
                    'payRequestId'  => (string)$answer['payRequestId'],
                    'transactionId' => (string)($answer['transactionId'] ?? ''),
                ];
            }
        }

        if ($knownIds !== null) {
            $answered = array_map(static fn($answer) => (string)($answer['payRequestId'] ?? ''), $answers);
            if (array_diff($knownIds, $answered) !== []) {
                return ['action' => self::LEAVE];
            }
        }

        foreach ($answers as $answer) {
            if (self::decide(false, $answer['status'] ?? null) !== self::FAIL) {
                return ['action' => self::LEAVE];
            }
        }

        return ['action' => self::FAIL];
    }

    /**
     * The recorded pay requests as a list, whatever shape the meta came back in.
     *
     * @param mixed $recorded
     * @return list<array{id: string, amount: string, reference: string, at: int, response: array}>
     */
    private static function recordedList($recorded): array
    {
        if (!is_array($recorded)) {
            return [];
        }
        $list = [];
        foreach ($recorded as $entry) {
            if (is_array($entry) && isset($entry['id'])) {
                $list[] = [
                    'id'        => (string)$entry['id'],
                    'amount'    => (string)($entry['amount'] ?? ''),
                    'reference' => (string)($entry['reference'] ?? ''),
                    'at'        => (int)($entry['at'] ?? 0),
                    'response'  => is_array($entry['response'] ?? null) ? $entry['response'] : [],
                    'choices'   => (string)($entry['choices'] ?? ''),
                ];
            }
        }

        return $list;
    }
}
