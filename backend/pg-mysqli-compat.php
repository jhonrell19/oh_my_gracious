<?php
declare(strict_types=1);
/** Inactive unless DB_DRIVER=pgsql; never connect with browser-exposed credentials. */
final class PgMysqliResult {
    public int $num_rows;
    private int $at=0;
    public function __construct(private array $rows){$this->num_rows=count($rows);}
    public function fetch_assoc(): ?array {return $this->rows[$this->at++]??null;}
    public function fetch_row(): ?array {$x=$this->fetch_assoc();return $x===null?null:array_values($x);}
    public function fetch_all(int $mode=MYSQLI_ASSOC): array {$r=array_slice($this->rows,$this->at);$this->at=count($this->rows);return $mode===MYSQLI_NUM?array_map('array_values',$r):$r;}
    public function free(): void {$this->rows=[];$this->num_rows=0;}
}
final class PgMysqliStatement {
    public int $affected_rows=0;
    public int $num_rows=0;
    private array $args=[];
    private ?PgMysqliResult $result=null;
    public function __construct(private PgMysqliConnection $conn,private string $sql){}
    public function bind_param(string $types,&...$args): bool {
        if(strlen($types)!==count($args)||strspn($types,'isdb')!==strlen($types))throw new InvalidArgumentException('Invalid parameter types.');
        $this->args=[];
        foreach($args as $i=>&$v)$this->args[$i]=&$v;
        return true;
    }
    public function execute(): bool {[$this->result,$this->affected_rows]=$this->conn->executeSql($this->sql,$this->args);$this->num_rows=$this->result->num_rows;return true;}
    public function get_result(): PgMysqliResult {if($this->result===null)throw new RuntimeException('Statement not executed.');return $this->result;}
    public function close(): bool {$this->result=null;return true;}
}
final class PgMysqliConnection {
    public int $insert_id=0;
    public int $affected_rows=0;
    public function __construct(private PDO $pdo){}
    public function prepare(string $sql): PgMysqliStatement {return new PgMysqliStatement($this,$sql);}
    public function query(string $sql): PgMysqliResult {[$r,$this->affected_rows]=$this->executeSql($sql);return $r;}
    public function begin_transaction(): bool{return $this->pdo->beginTransaction();}
    public function commit(): bool{return $this->pdo->commit();}
    public function rollback(): bool{return !$this->pdo->inTransaction()||$this->pdo->rollBack();}
    public function real_escape_string(string $s): string {
        $q=$this->pdo->quote($s);
        if($q===false)throw new RuntimeException('Cannot quote SQL.');
        return substr($q,1,-1);
    }
    /** @return array{0:PgMysqliResult,1:int} */
    public function executeSql(string $original,array $arguments=[]): array {
        $sql=self::translateSql($original);
        $st=$this->pdo->prepare($sql);
        if($st===false)throw new RuntimeException('PostgreSQL prepare failed.');
        foreach(array_values($arguments) as $i=>$value){
            $st->bindValue($i+1,$value,$value===null?PDO::PARAM_NULL:(is_int($value)?PDO::PARAM_INT:PDO::PARAM_STR));
        }
        $st->execute();
        $affected=$st->rowCount();
        $rows=$st->columnCount()?$st->fetchAll(PDO::FETCH_ASSOC):[];
        $this->affected_rows=$affected;
        $this->insert_id=0;
        if(preg_match('/^\s*INSERT\s+INTO\b/i',$sql)&&$affected>0&&isset($rows[0]['id']))$this->insert_id=(int)$rows[0]['id'];
        return [new PgMysqliResult($rows),$affected];
    }
    /** Translate known MySQL expressions; fail closed for unknown vendor syntax. */
    public static function translateSql(string $sql): string {
        $sql=trim($sql);
        if($sql==='')throw new InvalidArgumentException('Empty SQL.');
        // In the original MySQL application, double quotes denote string literals.
        $sql=preg_replace_callback('/"((?:[^"\\\\]|\\\\.)*)"/',static function(array $m): string{return "'".str_replace("'","''",stripcslashes($m[1]))."'";},$sql);
        $sql=str_replace(chr(96),'"',$sql);
        $sql=preg_replace('/\bIFNULL\s*\(/i','COALESCE(',$sql);
        $sql=preg_replace('/\bCURDATE\s*\(\s*\)/i','CURRENT_DATE',$sql);
        $sql=preg_replace("/YEARWEEK\(paid_at\s*,\s*1\)\s*=\s*YEARWEEK\(CURRENT_DATE\s*,\s*1\)/i","DATE_TRUNC('week', paid_at) = DATE_TRUNC('week', CURRENT_DATE::timestamp)",$sql);
        $sql=preg_replace("/YEAR\(paid_at\)\s*=\s*YEAR\(CURRENT_DATE\)\s+AND\s+MONTH\(paid_at\)\s*=\s*MONTH\(CURRENT_DATE\)/i","DATE_TRUNC('month', paid_at) = DATE_TRUNC('month', CURRENT_DATE::timestamp)",$sql);
        $sql=preg_replace('/\bNOW\(\)\s*-\s*INTERVAL\s+(\d+)\s+MINUTE\b/i',"NOW() - INTERVAL '$1 minutes'",$sql);
        $sql=preg_replace_callback('/\bINTERVAL\s+(\d+)\s+(MINUTE|HOUR|DAY)\b/i',static fn(array $m): string => "INTERVAL '".$m[1].' '.strtolower($m[2])."s'",$sql);
        $sql=preg_replace('/\bTIMESTAMPDIFF\(\s*SECOND\s*,\s*created_at\s*,\s*NOW\(\)\s*\)/i','EXTRACT(EPOCH FROM (NOW() - created_at))::integer',$sql);
        // Preserve PDO's '?' placeholders in named advisory locks. $1 would be
        // interpreted as a PostgreSQL parameter without the matching PDO binding.
        $sql=preg_replace_callback('/\bGET_LOCK\(\s*(\?|\'[^\']*\')\s*,\s*\d+\s*\)/i',
            static fn(array $m): string => '(pg_try_advisory_lock(hashtext('.$m[1].')))::integer', $sql);
        $sql=preg_replace_callback('/\bRELEASE_LOCK\(\s*(\?|\'[^\']*\')\s*\)/i',
            static fn(array $m): string => '(pg_advisory_unlock(hashtext('.$m[1].')))::integer', $sql);
        $sql=preg_replace("/GROUP_CONCAT\(CONCAT\(bi\.service_name,IF\(bi\.quantity\s*>\s*1,CONCAT\(' x',bi\.quantity\),''\)\) ORDER BY bi\.id SEPARATOR ', '\)/i","STRING_AGG(bi.service_name || CASE WHEN bi.quantity > 1 THEN ' x' || bi.quantity::text ELSE '' END, ', ' ORDER BY bi.id)",$sql);
        $sql=preg_replace("/GROUP_CONCAT\(bi\.service_id ORDER BY bi\.id\)/i","STRING_AGG(bi.service_id::text, ',' ORDER BY bi.id)",$sql);
        $sql=preg_replace("/GROUP_CONCAT\(bi\.service_name ORDER BY bi\.id SEPARATOR ', '\)/i","STRING_AGG(bi.service_name, ', ' ORDER BY bi.id)",$sql);
        if(stripos($sql,'JOIN payments p ')!==false&&stripos($sql,'GROUP BY b.id')!==false)$sql=preg_replace('/\bGROUP BY b\.id\b/i','GROUP BY b.id, p.id',$sql);
        $ignore=(bool)preg_match('/^\s*INSERT\s+IGNORE\s+INTO\b/i',$sql);
        $sql=preg_replace('/^\s*INSERT\s+IGNORE\s+INTO\b/i','INSERT INTO',$sql);
        if($ignore)$sql=rtrim($sql,"; \t\r\n").' ON CONFLICT DO NOTHING';
        if(preg_match('/\bON DUPLICATE KEY UPDATE\b/i',$sql)){
            if(preg_match('/^INSERT INTO\s+system_settings\s*\(/i',$sql))$target='setting_key';
            elseif(preg_match('/^INSERT INTO\s+auth_identities\s*\(/i',$sql))$target='user_id, provider';
            else throw new RuntimeException('Unsupported MySQL upsert target.');
            $sql=preg_replace('/\bON DUPLICATE KEY UPDATE\b/i',"ON CONFLICT ($target) DO UPDATE SET",$sql);
            $sql=preg_replace('/\bVALUES\(\s*([a-z_][a-z0-9_]*)\s*\)/i','EXCLUDED.$1',$sql);
        }
        if(preg_match('/^INSERT\s+INTO\s+([a-z_][a-z0-9_]*)\b/i',$sql,$m)&&in_array(strtolower($m[1]),[
            'audit_logs','auth_identities','bookings','booking_items','booking_slots',
            'booking_time_slots','email_verification_tokens','login_attempts',
            // payment_checkout_requests (booking_id key) and payment_webhook_events (event_key key)
            // are intentionally absent: callers never read insert_id for them.
            'payments',
            'saved_designs','security_attempts','services','technicians','users',
            'notifications','password_reset_tokens'
        ],true)&&!preg_match('/\bRETURNING\b/i',$sql))$sql=rtrim($sql,'; ').' RETURNING id';
        foreach(['GROUP_CONCAT(','GET_LOCK(','RELEASE_LOCK(','INSERT IGNORE','ON DUPLICATE KEY','TIMESTAMPDIFF(','CURDATE(','YEARWEEK(','YEAR(','MONTH('] as $bad)
            if(stripos($sql,$bad)!==false)throw new RuntimeException('Untranslated MySQL construct: '.$bad);
        return $sql;
    }
}
