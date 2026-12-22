<?php

/**
 * ArabyHost domain registrar module for WHMCS.
 *
 * Sells domain names to your clients through your ArabyHost reseller account: you pay for each name from a prepaid
 * balance in Egyptian pounds or US dollars.
 *
 * @see https://arabyhost.com/en/domain-reseller/
 *
 * @license MIT
 */
if (! defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

require_once __DIR__.'/lib/ApiException.php';
require_once __DIR__.'/lib/ApiClient.php';
require_once __DIR__.'/lib/Order.php';
require_once __DIR__.'/lib/Records.php';

use WHMCS\Database\Capsule;
use WHMCS\Domain\TopLevel\ImportItem;
use WHMCS\Domains\DomainLookup\ResultsList as LookupResults;
use WHMCS\Domains\DomainLookup\SearchResult;
use WHMCS\Module\Registrar\Arabyhost\ApiClient;
use WHMCS\Module\Registrar\Arabyhost\ApiException;
use WHMCS\Module\Registrar\Arabyhost\Order;
use WHMCS\Module\Registrar\Arabyhost\Records;
use WHMCS\Results\ResultsList as PriceResults;

function arabyhost_MetaData()
{
    return [
        'DisplayName' => 'ArabyHost',
        'APIVersion' => '1.1',
        // The first year and the renewal can have different prices.
        'NonLinearRegistrationPricing' => true,
    ];
}

function arabyhost_getConfigArray()
{
    return [
        'FriendlyName' => ['Type' => 'System', 'Value' => 'ArabyHost'],
        'Description' => [
            'Type' => 'System',
            'Value' => 'Domain names paid from a prepaid balance in Egyptian pounds or US dollars. Ask for a reseller account at https://arabyhost.com/en/domain-reseller/',
        ],
        'ApiKey' => [
            'FriendlyName' => 'API key',
            'Type' => 'password',
            'Size' => '60',
            'Description' => 'From the Domain API page of your ArabyHost panel. Hold the key to the IP address of this server there.',
        ],
        'AccountPointing' => [
            'FriendlyName' => 'Default pointing',
            'Type' => 'yesno',
            'Description' => 'Point new names where your ArabyHost account says, and ignore the nameservers of the WHMCS order.',
        ],
        'AlwaysPrivate' => [
            'FriendlyName' => 'WHOIS privacy',
            'Type' => 'yesno',
            'Default' => 'on',
            'Description' => 'Turn WHOIS privacy on for every new name, also when the client did not order ID protection. It costs you nothing.',
        ],
        'DnsTakeover' => [
            'FriendlyName' => 'DNS management',
            'Type' => 'yesno',
            'Description' => 'Let a client who saves DNS records move a name off its nameservers. Without this, records can be saved only on names that already use the registry\'s DNS.',
        ],
    ];
}

// ---------------------------------------------------------------- purchases

function arabyhost_RegisterDomain($params)
{
    return arabyhost_run('RegisterDomain', $params, function (ApiClient $api, $name) use ($params) {
        $body = [
            'domain' => $name,
            'years' => (int) $params['regperiod'],
            'contact' => arabyhost_owner($params),
            'privacy' => arabyhost_on($params, 'AlwaysPrivate') || ! empty($params['idprotection']),
        ] + arabyhost_pointing($params);
        // A name can only be registered while nobody holds it, so an earlier order of ours that still holds it is this one.
        Order::place($api, '/domains', $body, 'register|'.$name.'|'.$params['domainid'], function (array $placed) {
            return $placed['order']['status'] === 'pending'
                || (isset($placed['domain']['status']) && in_array($placed['domain']['status'], ['active', 'registering'], true));
        });

        return ['success' => true];
    });
}

function arabyhost_TransferDomain($params)
{
    return arabyhost_run('TransferDomain', $params, function (ApiClient $api, $name) use ($params) {
        $code = trim(arabyhost_text(isset($params['eppcode']) ? $params['eppcode'] : ''));
        if ($code === '') {
            throw new ApiException('auth_code', 'Enter the transfer (EPP) code the client got from the current registrar.');
        }
        $body = ['domain' => $name, 'auth_code' => $code, 'contact' => arabyhost_owner($params)] + arabyhost_pointing($params);
        Order::place($api, '/domains/transfer', $body, 'transfer|'.$name.'|'.$params['domainid'].'|'.$code, function (array $placed) {
            return $placed['order']['status'] === 'pending'
                || (isset($placed['domain']['status']) && in_array($placed['domain']['status'], ['active', 'transfer_pending'], true));
        });

        return ['success' => true];
    });
}

function arabyhost_RenewDomain($params)
{
    return arabyhost_run('RenewDomain', $params, function (ApiClient $api, $name) use ($params) {
        $years = (int) $params['regperiod'];
        // The date WHMCS holds moves only once a renewal is known to have worked, so a repeated call keeps its id.
        $known = arabyhost_knownExpiry($params);
        if ($known === null) {
            $now = $api->get('/domains/'.rawurlencode($name));
            $known = (string) $now['expires_at'];
        }
        Order::place($api, '/domains/'.rawurlencode($name).'/renew', ['years' => $years], 'renew|'.$name.'|'.$known.'|'.$years, function (array $placed) use ($known, $years) {
            if ($placed['order']['status'] === 'pending') {
                return true;
            }
            // The renewal is there when the registry's date is already these years past the one WHMCS holds.
            $reached = isset($placed['domain']['expires_at']) ? strtotime($placed['domain']['expires_at']) : false;
            $wanted = strtotime($known.' +'.$years.' years -5 days');

            return $reached !== false && $wanted !== false && $reached >= $wanted;
        });

        return ['success' => true];
    });
}

// ---------------------------------------------------------------- a name's settings

function arabyhost_GetNameservers($params)
{
    return arabyhost_run('GetNameservers', $params, function (ApiClient $api, $name) {
        $domain = $api->get('/domains/'.rawurlencode($name));
        $answer = [];
        foreach (array_slice(array_values($domain['nameservers']), 0, 5) as $i => $nameserver) {
            $answer['ns'.($i + 1)] = $nameserver;
        }

        return $answer;
    });
}

function arabyhost_SaveNameservers($params)
{
    return arabyhost_run('SaveNameservers', $params, function (ApiClient $api, $name) use ($params) {
        $nameservers = arabyhost_nameservers($params);
        if (count($nameservers) < 2) {
            throw new ApiException('nameservers', 'Enter at least two nameservers.');
        }
        $api->put('/domains/'.rawurlencode($name).'/nameservers', ['nameservers' => $nameservers]);

        return ['success' => true];
    });
}

function arabyhost_GetRegistrarLock($params)
{
    return arabyhost_run('GetRegistrarLock', $params, function (ApiClient $api, $name) {
        $domain = $api->get('/domains/'.rawurlencode($name));

        return $domain['locked'] === false ? 'unlocked' : 'locked';
    });
}

function arabyhost_SaveRegistrarLock($params)
{
    return arabyhost_run('SaveRegistrarLock', $params, function (ApiClient $api, $name) use ($params) {
        if ($params['lockenabled'] === 'locked') {
            $api->post('/domains/'.rawurlencode($name).'/lock', [], 45);
        } else {
            // The API unlocks a name by giving its transfer code, which the client asks for separately.
            $api->get('/domains/'.rawurlencode($name).'/auth-code', 45);
        }

        return ['success' => true];
    });
}

function arabyhost_GetEPPCode($params)
{
    return arabyhost_run('GetEPPCode', $params, function (ApiClient $api, $name) {
        $answer = $api->get('/domains/'.rawurlencode($name).'/auth-code', 45);

        return ['eppcode' => htmlspecialchars($answer['auth_code'], ENT_QUOTES, 'UTF-8')];
    });
}

function arabyhost_IDProtectToggle($params)
{
    return arabyhost_run('IDProtectToggle', $params, function (ApiClient $api, $name) use ($params) {
        $api->put('/domains/'.rawurlencode($name).'/privacy', ['enabled' => (bool) $params['protectenable']]);

        return ['success' => true];
    });
}

function arabyhost_GetContactDetails($params)
{
    return arabyhost_run('GetContactDetails', $params, function (ApiClient $api, $name) {
        $answer = $api->get('/domains/'.rawurlencode($name).'/contact');
        $owner = $answer['contact'];

        return ['Registrant' => [
            'Full Name' => $owner['name'],
            'Email' => $owner['email'],
            'Address' => $owner['address'],
            'City' => $owner['city'],
            'Postcode' => $owner['zip'],
            'Country' => $owner['country'],
            'Phone Number' => $owner['phone_cc'].'.'.$owner['phone'],
        ]];
    });
}

function arabyhost_SaveContactDetails($params)
{
    return arabyhost_run('SaveContactDetails', $params, function (ApiClient $api, $name) use ($params) {
        $new = isset($params['contactdetails']['Registrant']) ? $params['contactdetails']['Registrant'] : [];
        $field = function (array $names) use ($new) {
            foreach ($names as $key) {
                if (isset($new[$key]) && trim((string) $new[$key]) !== '') {
                    return trim(arabyhost_text($new[$key]));
                }
            }

            return '';
        };
        // "Use an existing contact" in the client area sends WHMCS's own field names instead of ours.
        $full = $field(['Full Name']);
        list($cc, $phone) = arabyhost_phone($field(['Phone Number', 'Phone']), '');
        $api->put('/domains/'.rawurlencode($name).'/contact', ['contact' => [
            'name' => $full !== '' ? $full : trim($field(['First Name']).' '.$field(['Last Name'])),
            'email' => $field(['Email', 'Email Address']),
            'phone_cc' => $cc,
            'phone' => $phone,
            'address' => $field(['Address']) !== '' ? $field(['Address']) : trim($field(['Address 1']).' '.$field(['Address 2'])),
            'city' => $field(['City']),
            'zip' => $field(['Postcode', 'Zip', 'ZIP']),
            'country' => $field(['Country']),
        ]]);

        return ['success' => true];
    });
}

function arabyhost_GetDNS($params)
{
    return arabyhost_run('GetDNS', $params, function (ApiClient $api, $name) {
        return Records::toWhmcs($api->get('/domains/'.rawurlencode($name).'/dns'));
    });
}

function arabyhost_SaveDNS($params)
{
    return arabyhost_run('SaveDNS', $params, function (ApiClient $api, $name) use ($params) {
        $set = Records::fromWhmcs(isset($params['dnsrecords']) ? (array) $params['dnsrecords'] : [], $name);
        $now = $api->get('/domains/'.rawurlencode($name).'/dns');
        if (! $now['active']) {
            if ($set['records'] === [] && $set['forward'] === null) {
                return ['success' => true];
            }
            if ($now['nameservers'] !== [] && ! arabyhost_on($params, 'DnsTakeover')) {
                throw new ApiException('nameservers', 'This name uses the nameservers '.implode(', ', $now['nameservers']).'. Its records are edited where those nameservers are.');
            }
        }
        $api->put('/domains/'.rawurlencode($name).'/dns', $set);

        return ['success' => true];
    });
}

// ---------------------------------------------------------------- search and prices

function arabyhost_CheckAvailability($params)
{
    return arabyhost_run('CheckAvailability', $params, function (ApiClient $api) use ($params) {
        return arabyhost_lookup($api, $params, false);
    });
}

function arabyhost_DomainSuggestionOptions()
{
    return [];
}

/** The same name in the other extensions you sell: only the ones that can be bought. */
function arabyhost_GetDomainSuggestions($params)
{
    return arabyhost_run('GetDomainSuggestions', $params, function (ApiClient $api) use ($params) {
        return arabyhost_lookup($api, $params, true);
    });
}

function arabyhost_GetTldPricing(array $params)
{
    return arabyhost_run('GetTldPricing', $params, function (ApiClient $api) {
        $list = $api->get('/prices', 60);
        $results = new PriceResults();
        foreach ($list['tlds'] as $row) {
            $years = max(1, (int) $row['min_years']);
            // WHMCS wants the price of the shortest term; the API gives the price of one year.
            $results[] = (new ImportItem())
                ->setExtension('.'.$row['tld'])
                ->setMinYears($years)
                ->setMaxYears((int) $row['max_years'])
                ->setRegisterPrice(round($row['register'] * $years, 2))
                ->setRenewPrice(round($row['renew'] * $years, 2))
                ->setTransferPrice((float) $row['transfer'])
                ->setCurrency($list['currency'])
                ->setEppRequired(true);
        }

        return $results;
    });
}

// ---------------------------------------------------------------- the daily sync

function arabyhost_Sync($params)
{
    return arabyhost_run('Sync', $params, function (ApiClient $api, $name) {
        $domain = $api->get('/domains/'.rawurlencode($name));
        $date = $domain['expires_at'];
        if ($domain['status'] === 'gone') {
            $left = $date !== null && $date > gmdate('Y-m-d');

            return ['active' => false, 'cancelled' => ! $left, 'transferredAway' => $left] + ($date !== null ? ['expirydate' => $date] : []);
        }
        if ($date === null || ! in_array($domain['status'], ['active', 'expired'], true)) {
            throw new ApiException('waiting', 'The registry has not confirmed this name yet.');
        }

        return ['active' => $domain['status'] === 'active', 'expired' => $domain['status'] === 'expired', 'cancelled' => false, 'transferredAway' => false, 'expirydate' => $date];
    });
}

function arabyhost_TransferSync($params)
{
    return arabyhost_run('TransferSync', $params, function (ApiClient $api, $name) {
        $domain = $api->get('/domains/'.rawurlencode($name));
        if ($domain['status'] === 'active' && $domain['expires_at'] !== null) {
            return ['completed' => true, 'expirydate' => $domain['expires_at']];
        }
        if ($domain['status'] === 'gone') {
            return ['failed' => true, 'reason' => 'The transfer did not arrive: the current registrar or the owner refused it, or the code was wrong. Its charge was given back.'];
        }

        return [];
    });
}

// ---------------------------------------------------------------- helpers

/** Runs one module function: the name it is about, the API, and errors in the shape WHMCS shows. */
function arabyhost_run($action, $params, $work)
{
    try {
        $name = '';
        if (isset($params['sld'], $params['tld'])) {
            $name = ! empty($params['is_idn']) && ! empty($params['domain_punycode'])
                ? $params['domain_punycode']
                : $params['sld'].'.'.ltrim($params['tld'], '.');
        }

        return $work(new ApiClient(isset($params['ApiKey']) ? $params['ApiKey'] : '', $action), strtolower($name));
    } catch (ApiException $e) {
        return ['error' => $e->forWhmcs()];
    } catch (Exception $e) {
        return ['error' => $e->getMessage()];
    }
}

function arabyhost_on($params, $setting)
{
    return ! empty($params[$setting]) && $params[$setting] !== 'off';
}

/** WHMCS keeps text with HTML entities (O&#039;Neil): the registry wants the letters. */
function arabyhost_text($value)
{
    return html_entity_decode((string) $value, ENT_QUOTES, 'UTF-8');
}

function arabyhost_nameservers($params)
{
    $list = [];
    for ($i = 1; $i <= 5; $i++) {
        $one = isset($params['ns'.$i]) ? strtolower(rtrim(trim($params['ns'.$i]), '.')) : '';
        if ($one !== '') {
            $list[] = $one;
        }
    }

    return array_values(array_unique($list));
}

/** The nameservers of the order. Nothing when the account's own default should be used. */
function arabyhost_pointing($params)
{
    $nameservers = arabyhost_nameservers($params);

    return arabyhost_on($params, 'AccountPointing') || count($nameservers) < 2 ? [] : ['nameservers' => $nameservers];
}

function arabyhost_owner($params)
{
    list($cc, $phone) = arabyhost_phone(
        isset($params['fullphonenumber']) && $params['fullphonenumber'] !== '' ? $params['fullphonenumber'] : $params['phonenumber'],
        isset($params['phonecc']) ? $params['phonecc'] : ''
    );

    return [
        'name' => trim(arabyhost_text($params['firstname']).' '.arabyhost_text($params['lastname'])),
        'email' => trim(arabyhost_text($params['email'])),
        'phone_cc' => $cc,
        'phone' => $phone,
        'address' => trim(arabyhost_text($params['address1']).' '.arabyhost_text(isset($params['address2']) ? $params['address2'] : '')),
        'city' => trim(arabyhost_text($params['city'])),
        'zip' => trim(arabyhost_text($params['postcode'])),
        'country' => strtoupper($params['countrycode']),
    ];
}

/** "+20.1001234567" as WHMCS writes a full number, or a number with the calling code beside it. */
function arabyhost_phone($number, $cc)
{
    $number = trim((string) $number);
    if (preg_match('/^\+\s*(\d{1,4})[.\s](.+)$/', $number, $m)) {
        $cc = $m[1];
        $number = $m[2];
    }
    $cc = preg_replace('/\D+/', '', (string) $cc);

    return [$cc === '' ? '' : '+'.$cc, preg_replace('/\D+/', '', $number)];
}

/** The expiry date WHMCS holds for the name, or null when it has none. */
function arabyhost_knownExpiry($params)
{
    $date = (string) Capsule::table('tbldomains')->where('id', $params['domainid'])->value('expirydate');

    return preg_match('/^[1-9]\d{3}-\d\d-\d\d/', $date) ? substr($date, 0, 10) : null;
}

function arabyhost_lookup(ApiClient $api, $params, $onlyFree)
{
    $term = ! empty($params['isIdnDomain']) && ! empty($params['punyCodeSearchTerm']) ? $params['punyCodeSearchTerm'] : $params['searchTerm'];
    $term = strtolower(trim($term));
    $names = [];
    foreach ((array) $params['tldsToInclude'] as $tld) {
        $tld = ltrim(strtolower($tld), '.');
        $names[$term.'.'.$tld] = $tld;
    }

    $results = new LookupResults();
    foreach (array_chunk($names, 50, true) as $some) {
        foreach ($api->post('/domains/check', ['domains' => array_keys($some)], 45) as $row) {
            if (! isset($some[$row['domain']]) || ($onlyFree && $row['available'] !== true)) {
                continue;
            }
            $one = new SearchResult($term, $some[$row['domain']]);
            $one->setStatus(arabyhost_status($row));
            $results->append($one);
        }
    }

    return $results;
}

function arabyhost_status(array $row)
{
    if ($row['available'] === true) {
        return SearchResult::STATUS_NOT_REGISTERED;
    }
    $by = [
        'not_available' => SearchResult::STATUS_REGISTERED,
        'taken' => SearchResult::STATUS_REGISTERED,
        'premium' => SearchResult::STATUS_RESERVED,
        'tld_unsupported' => SearchResult::STATUS_TLD_NOT_SUPPORTED,
    ];

    return isset($by[$row['reason']]) ? $by[$row['reason']] : SearchResult::STATUS_UNKNOWN;
}
