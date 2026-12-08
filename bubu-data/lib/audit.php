<?php
/** Tenant-scoped, bounded audit history and CSV download. */
require_once __DIR__ . '/db.php';
class Audit
{
    public static function operator(string $action, string $customerId = ''): void
    {
        $stmt = db()->prepare(
            'INSERT INTO operator_audit_log (customer_id,action,timestamp) VALUES (?,?,?)',
        );
        $stmt->execute([$customerId, $action, time()]);
    }
    public static function operatorHistory(): array
    {
        return db()
            ->query('SELECT * FROM operator_audit_log ORDER BY timestamp DESC,id DESC LIMIT 50')
            ->fetchAll();
    }
    public static function log(
        string $customerId,
        ?string $agentId,
        string $action,
        string $path = '',
    ): void {
        $stmt = db()->prepare(
            'INSERT INTO audit_log (customer_id, agent_id, action, path, timestamp) VALUES (?, ?, ?, ?, ?)',
        );
        $stmt->execute([$customerId, $agentId, $action, $path, time()]);
    }
    public static function filters(array $input): array
    {
        $result = ['action' => '', 'from' => '', 'to' => ''];
        foreach ($result as $key => $_) {
            if (!isset($input[$key])) {
                continue;
            }
            if (!is_string($input[$key])) {
                throw new DomainException('Invalid activity filter.', 400);
            }
            $value = trim($input[$key]);
            if ($key === 'action') {
                if (strlen($value) > 100 || !mb_check_encoding($value, 'UTF-8')) {
                    throw new DomainException('The action filter is too long.', 400);
                }
            } elseif ($value !== '') {
                $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value);
                if (!$date || $date->format('Y-m-d') !== $value) {
                    throw new DomainException('Enter dates as YYYY-MM-DD.', 400);
                }
            }
            $result[$key] = $value;
        }
        if ($result['from'] !== '' && $result['to'] !== '' && $result['from'] > $result['to']) {
            throw new DomainException('The start date must be on or before the end date.', 400);
        }
        return $result;
    }
    public static function listForCustomer(
        string $customerId,
        int $limit = 50,
        int $offset = 0,
        array $filters = [],
    ): array {
        $filters = self::filters($filters);
        $where = ['a.customer_id = ?'];
        $args = [$customerId];
        if ($filters['action'] !== '') {
            $where[] = 'instr(a.action, ?) > 0';
            $args[] = $filters['action'];
        }
        if ($filters['from'] !== '') {
            $where[] = 'a.timestamp >= ?';
            $args[] = (new DateTimeImmutable($filters['from']))->getTimestamp();
        }
        if ($filters['to'] !== '') {
            $where[] = 'a.timestamp < ?';
            $args[] = (new DateTimeImmutable($filters['to']))->modify('+1 day')->getTimestamp();
        }
        $stmt = db()->prepare(
            'SELECT a.*, t.name AS agent_name FROM audit_log a LEFT JOIN agent_tokens t ON a.agent_id=t.id AND a.customer_id=t.customer_id WHERE ' .
                implode(' AND ', $where) .
                ' ORDER BY a.timestamp DESC,a.id DESC LIMIT ? OFFSET ?',
        );
        $args[] = max(1, min(10000, $limit));
        $args[] = max(0, min(100000, $offset));
        $stmt->execute($args);
        return $stmt->fetchAll();
    }
    public static function csvCell(string $value): string
    {
        return preg_match('/^[\s]*[=+\-@]/u', $value) ? "'" . $value : $value;
    }
}
