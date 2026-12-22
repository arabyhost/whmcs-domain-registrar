<?php

namespace WHMCS\Module\Registrar\Arabyhost;

/** DNS records between WHMCS's rows (hostname, type, address, priority) and the API's (type, host, value, priority). */
class Records
{
    const TYPES = ['A', 'AAAA', 'CNAME', 'MX', 'TXT'];

    public static function toWhmcs(array $state)
    {
        if (! $state['active']) {
            return [];
        }
        $rows = [];
        foreach ($state['records'] as $record) {
            $rows[] = [
                'hostname' => $record['host'],
                'type' => $record['type'],
                'address' => htmlspecialchars($record['value'], ENT_QUOTES, 'UTF-8'),
                'priority' => isset($record['priority']) ? $record['priority'] : '',
            ];
        }
        if (! empty($state['forward']['url'])) {
            $rows[] = ['hostname' => '@', 'type' => 'URL', 'address' => htmlspecialchars($state['forward']['url'], ENT_QUOTES, 'UTF-8'), 'priority' => ''];
        }

        return $rows;
    }

    /** @return array{records: array, forward: array|null} */
    public static function fromWhmcs(array $rows, $name)
    {
        $records = [];
        $forward = null;
        foreach ($rows as $row) {
            $value = trim(html_entity_decode(isset($row['address']) ? (string) $row['address'] : '', ENT_QUOTES, 'UTF-8'));
            if ($value === '') {
                continue; // An emptied row is how WHMCS deletes a record.
            }
            $host = self::host(isset($row['hostname']) ? (string) $row['hostname'] : '', $name);
            $type = strtoupper(trim((string) $row['type']));
            if ($type === 'URL') {
                if ($host !== '@' || $forward !== null) {
                    throw new ApiException('dns', 'A name can be forwarded once, from the name itself (@).');
                }
                $forward = ['url' => $value, 'permanent' => true];

                continue;
            }
            if (! in_array($type, self::TYPES, true)) {
                throw new ApiException('dns', $type.' records are not offered. Use A, AAAA, CNAME, MX, TXT or URL redirect.');
            }
            $record = ['type' => $type, 'host' => $host, 'value' => $value];
            if ($type === 'MX') {
                $priority = isset($row['priority']) ? trim((string) $row['priority']) : '';
                $record['priority'] = ctype_digit($priority) ? (int) $priority : 10;
            }
            $records[] = $record;
        }

        return ['records' => $records, 'forward' => $forward];
    }

    /** "", "@" and "example.com" are the name itself; "www.example.com" is www. */
    private static function host($host, $name)
    {
        $host = strtolower(rtrim(trim($host), '.'));
        if ($host === '' || $host === '@' || $host === $name) {
            return '@';
        }
        $end = '.'.$name;

        return substr($host, -strlen($end)) === $end ? substr($host, 0, -strlen($end)) : $host;
    }
}
