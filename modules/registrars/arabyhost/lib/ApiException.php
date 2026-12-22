<?php

namespace WHMCS\Module\Registrar\Arabyhost;

/** An error from the API: a stable code to act on, and a sentence for people. */
class ApiException extends \Exception
{
    /** What concerns the reseller's account with us, not the person whose name it is. */
    const ACCOUNT = ['invalid_key', 'ip_not_allowed', 'partner_paused', 'insufficient_balance', 'daily_limit', 'rate_limited', 'no_answer'];

    /** @var string */
    public $reason;

    /** @var array */
    public $details;

    public function __construct($reason, $message, array $details = [])
    {
        parent::__construct($message);
        $this->reason = $reason;
        $this->details = $details;
    }

    /** The sentence WHMCS shows. A client never reads about the reseller's supplier, key or balance. */
    public function forWhmcs()
    {
        if (defined('CLIENTAREA') && in_array($this->reason, self::ACCOUNT, true)) {
            return 'The registrar cannot be reached right now. Please try again later or contact support.';
        }
        $text = $this->getMessage();
        $d = $this->details;
        if ($this->reason === 'insufficient_balance' && isset($d['price'], $d['balance'])) {
            $text .= sprintf(' Price: %s %3$s. Balance: %2$s %3$s.', $d['price'], $d['balance'], isset($d['currency']) ? $d['currency'] : '');
        } elseif ($this->reason === 'ip_not_allowed' && isset($d['ip'])) {
            $text .= ' Address seen: '.$d['ip'].'.';
        } elseif ($this->reason === 'invalid_years' && isset($d['min_years'], $d['max_years'])) {
            $text .= sprintf(' Allowed: %d to %d.', $d['min_years'], $d['max_years']);
        } elseif ($this->reason === 'invalid_request' && isset($d['fields']) && is_array($d['fields'])) {
            foreach ($d['fields'] as $field => $problems) {
                $text .= ' '.str_replace('contact.', 'owner ', $field).': '.implode(' ', (array) $problems);
            }
        } elseif (isset($d['reason']) && is_scalar($d['reason']) && $d['reason'] !== '') {
            $text .= ' ('.(isset($d['field']) && is_scalar($d['field']) ? $d['field'].': ' : '').$d['reason'].')';
        }

        return $text;
    }
}
