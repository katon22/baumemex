<?php
/**
 * NinjaSage ATM EXP Bot
 * Auto-farm mission buat grinding EXP tanpa capek
 *
 * Flow:
 *   checkVersion → login → loadCharacter → loop(startMission → finishMission)
 *
 * Cara pakai:
 *   1. Edit bagian CONFIG di bawah
 *   2. Jalanin: php bot_exp.php
 *
 * Requirement: PHP 7.4+, ext-curl, ext-openssl
 */

// ============================================================
// ⚙️  CONFIG - Edit bagian ini
// ============================================================
define('NS_USERNAME', 'bitho15');   // username akun game lo
define('NS_PASSWORD', 'Bagasjak0831');   // password akun game lo
define('MISSION_ID', 'auto');         // 'auto' untuk menyesuaikan level, atau isi statis misal 'msn_20'
// Grade C: msn_1 – msn_20
define('DELAY_SECS', 5);               // jeda antar loop (0-1 oke, jangan 0 buat jaga-jaga)
define('MAX_LOOPS', 0);  // 0 = infinite
define('BUILD_NUM', 'Public 0.56');   // versi game
define('CHAR_INDEX', 0);             // index karakter (0=pertama, 1=kedua, dst.) | -1 = tanya saat run
// ============================================================

define('AMF_GATEWAY', 'https://amf.ninjazenshin.online/');

// ============================================================
//  AMF0 ENCODER + AMF3 DECODER
//  Server NinjaSage terima AMF0 request tapi reply AMF3
// ============================================================
class AMF
{

    // ---- ENCODER (AMF0) ----

    public static function pack(string $service, array $args): string
    {
        // ZendAMFClient: connection.call(service, responder, args_array)
        // → AMF packet berisi 1 argument berupa Array (yang berisi semua args)
        // Bukan spread arguments!
        $body = "\x0A" . pack('N', count($args));
        foreach ($args as $v)
            $body .= self::encVal($v);
        $tgt = $service;
        $rsp = '/1';
        $pkt = "\x00\x03\x00\x00\x00\x01";
        $pkt .= pack('n', strlen($tgt)) . $tgt;
        $pkt .= pack('n', strlen($rsp)) . $rsp;
        $pkt .= pack('N', strlen($body)) . $body;
        return $pkt;
    }

    public static function encVal(mixed $v): string
    {
        if (is_null($v))
            return "\x05";
        if ($v === false)
            return "\x01\x00";
        if ($v === true)
            return "\x01\x01";
        if (is_numeric($v) && !is_string($v))
            return "\x00" . pack('E', (float) $v);
        if (is_string($v)) {
            if (strlen($v) > 65535)
                return "\x0C" . pack('N', strlen($v)) . $v;
            return "\x02" . pack('n', strlen($v)) . $v;
        }
        if (is_array($v) && array_is_list($v)) {
            $o = "\x0A" . pack('N', count($v));
            foreach ($v as $i)
                $o .= self::encVal($i);
            return $o;
        }
        if (is_array($v)) {
            $o = "\x03";
            foreach ($v as $k => $i)
                $o .= pack('n', strlen($k)) . $k . self::encVal($i);
            return $o . "\x00\x00\x09";
        }
        return "\x05";
    }

    // ---- DECODER: AMF0 envelope → AMF3 body ----

    public static function unpack(string $raw): mixed
    {
        try {
            $o = 2;
            // skip headers
            $hc = unpack('n', substr($raw, $o, 2))[1];
            $o += 2;
            for ($i = 0; $i < $hc; $i++) {
                $nl = unpack('n', substr($raw, $o, 2))[1];
                $o += 2 + $nl + 1;
                $bl = unpack('N', substr($raw, $o, 4))[1];
                $o += 4 + $bl;
            }
            // messages
            $mc = unpack('n', substr($raw, $o, 2))[1];
            $o += 2;
            for ($i = 0; $i < $mc; $i++) {
                $tl = unpack('n', substr($raw, $o, 2))[1];
                $o += 2 + $tl;
                $rl = unpack('n', substr($raw, $o, 2))[1];
                $o += 2 + $rl;
                $bl = unpack('N', substr($raw, $o, 4))[1];
                $o += 4;

                // Check if body starts with AMF3 marker (0x11)
                if (isset($raw[$o]) && ord($raw[$o]) === 0x11) {
                    $o++; // skip 0x11 marker
                    return self::dec3($raw, $o);
                }
                // Otherwise try AMF0
                return self::dec0($raw, $o)['v'];
            }
        } catch (\Throwable $e) {
            error_log("AMF unpack error: " . $e->getMessage());
        }
        return null;
    }

    // ---- AMF0 value decoder ----
    public static function dec0(string $buf, int &$o): array
    {
        if ($o >= strlen($buf))
            return ['v' => null];
        $t = ord($buf[$o++]);
        switch ($t) {
            case 0x00:
                $v = unpack('E', substr($buf, $o, 8))[1];
                $o += 8;
                return ['v' => $v];
            case 0x01:
                return ['v' => (bool) ord($buf[$o++])];
            case 0x02:
                $l = unpack('n', substr($buf, $o, 2))[1];
                $o += 2;
                $v = substr($buf, $o, $l);
                $o += $l;
                return ['v' => $v];
            case 0x05:
            case 0x06:
                return ['v' => null];
            case 0x08:
                $o += 4; // fall through
            case 0x03:
                $obj = [];
                while ($o < strlen($buf)) {
                    $kl = unpack('n', substr($buf, $o, 2))[1];
                    $o += 2;
                    if ($kl === 0 && isset($buf[$o]) && ord($buf[$o]) === 0x09) {
                        $o++;
                        break;
                    }
                    $k = substr($buf, $o, $kl);
                    $o += $kl;
                    $obj[$k] = self::dec0($buf, $o)['v'];
                }
                return ['v' => $obj];
            case 0x0A:
                $cnt = unpack('N', substr($buf, $o, 4))[1];
                $o += 4;
                $arr = [];
                for ($i = 0; $i < $cnt; $i++)
                    $arr[] = self::dec0($buf, $o)['v'];
                return ['v' => $arr];
            case 0x0C:
                $l = unpack('N', substr($buf, $o, 4))[1];
                $o += 4;
                $v = substr($buf, $o, $l);
                $o += $l;
                return ['v' => $v];
            case 0x11: // nested AMF3
                return ['v' => self::dec3($buf, $o)];
            default:
                return ['v' => null];
        }
    }

    // ---- AMF3 decoder ----
    // Reference objects / strings / traits (per AMF3 spec)
    private static array $amf3_str_refs = [];
    private static array $amf3_obj_refs = [];
    private static array $amf3_trait_refs = [];

    public static function dec3(string $buf, int &$o): mixed
    {
        if ($o >= strlen($buf))
            return null;
        $t = ord($buf[$o++]);
        switch ($t) {
            case 0x00:
                return null;          // undefined
            case 0x01:
                return null;          // null
            case 0x02:
                return false;         // false
            case 0x03:
                return true;          // true
            case 0x04:                       // integer (U29)
                return self::readU29($buf, $o);
            case 0x05:                       // double
                $v = unpack('E', substr($buf, $o, 8))[1];
                $o += 8;
                return $v;
            case 0x06:                       // string
                return self::readAmf3String($buf, $o);
            case 0x09:                       // array
                $ref = self::readU29($buf, $o);
                if (!($ref & 1))
                    return self::$amf3_obj_refs[$ref >> 1] ?? null; // by-ref
                $cnt = $ref >> 1;
                $obj = [];
                // assoc part
                while (($key = self::readAmf3String($buf, $o)) !== '') {
                    $obj[$key] = self::dec3($buf, $o);
                }
                // dense part
                for ($i = 0; $i < $cnt; $i++)
                    $obj[] = self::dec3($buf, $o);
                self::$amf3_obj_refs[] = $obj;
                return $obj;
            case 0x0A:                       // object
                $ref = self::readU29($buf, $o);
                // bit 0: inline-object (1) vs object-ref (0)
                if (!($ref & 1)) {
                    return self::$amf3_obj_refs[$ref >> 1] ?? null;
                }
                // bit 1: inline-trait (1) vs trait-ref (0)
                if (!($ref & 2)) {
                    // trait reference
                    $tidx = $ref >> 2;
                    $trait = self::$amf3_trait_refs[$tidx] ?? ['dynamic' => false, 'externalizable' => false, 'members' => []];
                } else {
                    // inline trait definition
                    // bit 2: externalizable
                    // bit 3: dynamic
                    // bits 4+: sealed member count
                    $externalizable = (bool) ($ref & 4);
                    $dynamic = (bool) ($ref & 8);
                    $member_count = $ref >> 4;
                    $class_name = self::readAmf3String($buf, $o);
                    $members = [];
                    for ($mi = 0; $mi < $member_count; $mi++) {
                        $members[] = self::readAmf3String($buf, $o);
                    }
                    $trait = ['dynamic' => $dynamic, 'externalizable' => $externalizable, 'members' => $members, 'class' => $class_name];
                    self::$amf3_trait_refs[] = $trait;
                }

                $obj = [];
                $obj_idx = count(self::$amf3_obj_refs);
                self::$amf3_obj_refs[] = &$obj;

                // sealed members
                foreach ($trait['members'] as $mk) {
                    $obj[$mk] = self::dec3($buf, $o);
                }
                // dynamic properties
                if ($trait['dynamic']) {
                    while ($o < strlen($buf)) {
                        $key = self::readAmf3String($buf, $o);
                        if ($key === '')
                            break;
                        $obj[$key] = self::dec3($buf, $o);
                    }
                }
                self::$amf3_obj_refs[$obj_idx] = $obj;
                return $obj;
            default:
                return null;
        }
    }

    private static function readU29(string $buf, int &$o): int
    {
        $n = 0;
        for ($i = 0; $i < 4; $i++) {
            $b = ord($buf[$o++]);
            if ($i < 3) {
                $n = ($n << 7) | ($b & 0x7F);
                if (!($b & 0x80))
                    break;
            } else {
                $n = ($n << 8) | $b;
            }
        }
        return $n;
    }

    private static function readAmf3String(string $buf, int &$o): string
    {
        $ref = self::readU29($buf, $o);
        if (!($ref & 1))
            return self::$amf3_str_refs[$ref >> 1] ?? ''; // by-ref
        $len = $ref >> 1;
        if ($len === 0)
            return '';
        $s = substr($buf, $o, $len);
        $o += $len;
        self::$amf3_str_refs[] = $s;
        return $s;
    }

    private static function readAmf3Trait(string $buf, int &$o, int $ref): array
    {
        // Check if it's a trait reference
        if (!($ref & 4)) { // trait ref
            $idx = $ref >> 2;
            return self::$amf3_trait_refs[$idx] ?? ['class' => '', 'dynamic' => false, 'externalizable' => false, 'members' => []];
        }
        $externalizable = (bool) ($ref & 8);
        $dynamic = (bool) ($ref & 16);
        $member_count = $ref >> 4;
        // Wait - actually bit layout: ref & 4 means inline trait
        // Let me re-check: for inline traits, read class name then members
        // Actually the bit layout for AMF3 object ref is:
        // bit 0: 1 = inline object (not obj ref)
        // bit 1: 1 = inline trait (not trait ref), 0 = trait ref
        // bit 2: 1 = externalizable
        // bit 3: 1 = dynamic
        // bits 4+: member-count
        $externalizable = (bool) ($ref & 4);
        $dynamic = (bool) ($ref & 8);
        $member_count = $ref >> 4;
        $class_name = self::readAmf3String($buf, $o);
        $members = [];
        for ($i = 0; $i < $member_count; $i++) {
            $members[] = self::readAmf3String($buf, $o);
        }
        $trait = ['class' => $class_name, 'dynamic' => $dynamic, 'externalizable' => $externalizable, 'members' => $members];
        self::$amf3_trait_refs[] = $trait;
        return $trait;
    }

    public static function resetRefs(): void
    {
        self::$amf3_str_refs = [];
        self::$amf3_obj_refs = [];
        self::$amf3_trait_refs = [];
    }
}

// ============================================================
//  HTTP CLIENT (cURL)
// ============================================================
class AMFClient
{
    private string $gw;
    private string $cookieJar = '';

    public function __construct(string $gateway)
    {
        $this->gw = $gateway;
        $this->cookieJar = tempnam(sys_get_temp_dir(), 'ns_bot_');
    }

    public function call(string $service, array $args): mixed
    {
        $pkt = AMF::pack($service, $args);
        $ch = curl_init($this->gw);
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $pkt,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => [
                'Content-Type: application/x-amf',
                'User-Agent: Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0.0.0 Safari/537.36',
                'Origin: https://ninjazenshin.online',
                'Referer: https://ninjazenshin.online/',
            ],
            CURLOPT_COOKIEFILE => $this->cookieJar,
            CURLOPT_COOKIEJAR => $this->cookieJar,
            CURLOPT_SSL_VERIFYPEER => false,
            CURLOPT_TIMEOUT => 30,
        ]);
        $resp = curl_exec($ch);
        $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = curl_error($ch);
        curl_close($ch);
        if ($resp === false || $code !== 200) {
            $err_log = "\n[DEBUG] CURL ERROR: $err | HTTP CODE: $code\n";
            if ($resp !== false) {
                $err_log .= "[DEBUG] Response Body: " . substr($resp, 0, 500) . "\n";
            }
            file_put_contents('amf_debug.log', $err_log, FILE_APPEND);
            echo $err_log;
            return null;
        }
        $unpacked = AMF::unpack($resp);
        if ($unpacked === null) {
            $err_log = "\n[DEBUG] AMF Unpack failed. Raw HTTP CODE: $code\n";
            $err_log .= "[DEBUG] Response Body (first 500 chars): " . substr($resp, 0, 500) . "\n";
            file_put_contents('amf_debug.log', $err_log, FILE_APPEND);
            echo $err_log;
        }
        return $unpacked;
    }
}

// ============================================================
//  UTILITIES
// ============================================================
/**
 * CUCSG.hash() dari AS3 = SHA-256 standard.
 * PHP hash('sha256', ...) kompatibel karena CUCSG.as implementasinya identik SHA-256.
 */
function cucsg(string $s): string
{
    return hash('sha256', $s);
}

/**
 * PM_PRNG.gen() dari AS3: seed = seed * 16807 % 2147483647 (Lehmer/Park-Miller PRNG)
 * Kembalikan array 4 angka uint yang digabung jadi string.
 */
function pm_prng_next(int &$seed): int
{
    // Gunakan bcmath supaya tidak overflow integer 32-bit di PHP
    $seed = (int) (bcmod(bcmul((string) $seed, '16807'), '2147483647'));
    return $seed;
}

/**
 * NumberUtil.getRandomNSeed(seed, main) dari AS3:
 *   _loc4_ = seed % bytesLoaded
 *   prng = new PM_PRNG(_loc4_)
 *   hasil = String(prng.nextInt()) * 4 kali digabung
 */
function get_random_nseed(float $seed, int $bytes_loaded): string
{
    $s = (int) ($seed % $bytes_loaded);
    if ($s <= 0)
        $s = abs($s) + 1;
    $out = '';
    // 4 iterasi PM_PRNG.nextInt()
    for ($i = 0; $i < 4; $i++) {
        $out .= (string) pm_prng_next($s);
    }
    return $out;
}

/**
 * Library.getSpecificItem(main, seed) = Library.getItemInfo("duar", main, seed)
 *
 * Dari Library.as line 43-44:
 *   _loc4_ = ((bytesTotal ^ bytesLoaded) + 1337 ^ seed ^ 1337 + 1337 ^ seed ^ 1337 + 1337 ^ 0x539
 *             & bytesLoaded % hair10001_level % bytesLoaded
 *             & bytesTotal  ^ hair10000_level % seed % 1333777
 *             + accessory2003_level).toString()
 *   return seed + CUCSG.hash(_loc4_) + seed + seed + seed + seed
 *
 * item_level default = 0 (dari Library.prefix() ketika item tidak ada di data)
 * Dengan level = 0:
 *   bytesLoaded % 0 = PHP: 0 (division by zero protection)
 *   bytesTotal ^ 0 = bytesTotal
 *   + 0 = tidak berpengaruh
 *
 * Simplifikasi dengan level = 0:
 *   _loc4_ = ((bytesTotal ^ bytesLoaded) + 1337 ^ (int)seed ^ 1337 + 1337 ^ (int)seed ^ 1337 + 1337 ^ 0x539
 *             & (bytesLoaded % 0 mod check) & bytesTotal ^ bytesTotal).toString()
 *
 * Karena `bytesLoaded % 0` adalah NaN di AS3 (hasilnya NaN % anything = NaN → &NaN = 0),
 * seluruh `& bytesLoaded % 0 % bytesLoaded & ...` bagian jadi 0.
 * Sehingga:
 *   _loc4_ = ((bytesTotal ^ bytesLoaded) + 1337 ^ seed_int ^ 1337 + 1337 ^ seed_int ^ 1337 + 1337 ^ 0x539).toString()
 */
function get_specific_item(float $seed, int $bytes_loaded = 8388608, int $bytes_total = 11434773): string
{
    $seed_int = (int) $seed;

    // Operator precedence di AS3: ^, &, +, % semua left-to-right
    // Ekspresi asli (dari AS3, perhatikan precedence):
    // (bytesTotal ^ bytesLoaded) + 1337 ^ seed ^ 1337 + 1337 ^ seed ^ 1337 + 1337 ^ 0x539
    // & (bytesLoaded % hair10001_level % bytesLoaded)
    // & (bytesTotal ^ hair10000_level % seed % 1333777 + accessory2003_level)
    //
    // Dengan item_level = 0 semua → modulo 0 = NaN di flash → & NaN = 0
    // Jadi: komp. setelah ^ 0x539 & 0 & 0 = 0 (karena x & 0 = 0)
    // Seluruh expression = ((bytesTotal ^ bytesLoaded) + 1337 ^ seed_int ^ (1337 + 1337) ^ seed_int ^ (1337 + 1337) ^ 0x539) & 0 + 0
    // Tapi & 0 hanya berlaku ke operand kiri langsung:
    // Lebih tepat: kita evaluasi left-to-right:
    // val = (bytesTotal ^ bytesLoaded)
    // val = val + 1337
    // val = val ^ seed_int         (ini XOR, bukan exponent)
    // val = val ^ 2674;    // 1337+1337
    // val = val ^ seed_int
    // val = val ^ 2674;
    // val = val ^ 0x539;
    // val = val & (bytesLoaded % 0 % bytesLoaded)  → & NaN → 0
    // val = 0 & (bytesTotal ^ 0 % seed % 1333777 + 0) → & anything → 0
    // Jadi _loc4_ = "0"
    //
    // Tapi ini asumsi bahwa semua item_level = 0. Mungkin ada nilai berbeda.
    // Kita hitung dengan asumsi tersebut terlebih dahulu:
    $val = $bytes_total ^ $bytes_loaded;
    $val = $val + 1337;
    $val = $val ^ $seed_int;
    $val = $val ^ 2674;    // 1337+1337
    $val = $val ^ $seed_int;
    $val = $val ^ 2674;
    $val = $val ^ 0x539;
    // & NaN (karena modulo by 0) = 0 di AS3 Flash integer arithmetic
    $val = 0;

    $loc4 = (string) $val;
    $h = cucsg($loc4);
    $s = (string) $seed_int;
    return $s . $h . $s . $s . $s . $s;
}

/**
 * Enkripsi password pakai AES-128-CBC persis kayak Crypt.as:
 *   Crypt.encrypt(password, Character.__, String(Character._))
 *
 * Di AS3:
 *   param1 = password  (data to encrypt)
 *   param2 = aes_key   (Character.__ → raw string)
 *   param3 = iv_seed   (String(Character._) → raw string of the number)
 *
 *   Hex.fromString(s) = byte-per-char encoding (Latin1)
 *   Hex.toArray(h)    = hex string → byte array
 *   PKCS5(16).pad()   = pad param3 bytes to multiple of 16
 *
 * Jadi:
 *   key_bytes = bytes of aes_key string (raw)
 *   iv_bytes  = bytes of string(seed), PKCS5-padded to 16
 *   data_bytes = bytes of password, PKCS5-padded
 *   output = base64(AES-128-CBC(data, key, iv))
 */
function encrypt_pass(string $pass, string $aes_key, float $seed): string
{
    try {
        // IV = PKCS5-pad raw bytes of string representation of seed
        $iv_str = (string) (int) $seed;
        $iv_raw = $iv_str;
        $needed = 16 - (strlen($iv_raw) % 16);
        if ($needed === 0)
            $needed = 16;
        $iv_raw .= str_repeat(chr($needed), $needed);
        $iv_raw = substr($iv_raw, 0, 16);

        // Key = raw bytes of aes_key string, pad/trim to 16
        $key = $aes_key;
        if (strlen($key) < 16) {
            $needed = 16 - (strlen($key) % 16);
            $key .= str_repeat(chr($needed), $needed);
        }
        $key = substr($key, 0, 16);

        // Data = raw bytes of password, PKCS5-pad
        $data = $pass;
        $needed = 16 - (strlen($data) % 16);
        if ($needed === 0)
            $needed = 16;
        $data .= str_repeat(chr($needed), $needed);

        $enc = openssl_encrypt($data, 'AES-128-CBC', $key, OPENSSL_RAW_DATA | OPENSSL_NO_PADDING, $iv_raw);
        if ($enc === false)
            throw new \Exception(openssl_error_string());
        return base64_encode($enc);
    } catch (\Throwable $e) {
        log_i("encrypt_pass failed: " . $e->getMessage() . ", sending plaintext", 'WARN');
        return $pass;
    }
}

function ts(): string
{
    return '[' . date('H:i:s') . '] ';
}
function ok(string $msg): void
{
    echo ts() . "\033[32m✔\033[0m $msg\n";
}
function err(string $msg): void
{
    echo ts() . "\033[31m✘\033[0m $msg\n";
}
function inf(string $msg): void
{
    echo ts() . "\033[36m→\033[0m $msg\n";
}
function wrn(string $msg): void
{
    echo ts() . "\033[33m!\033[0m $msg\n";
}
function pp(mixed $d): void
{
    echo json_encode($d, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) . "\n";
}
// Backward compat
function log_i(string $msg, string $lvl = 'INFO'): void
{
    match ($lvl) {
        'OK' => ok($msg),
        'ERR' => err($msg),
        'WARN' => wrn($msg),
        default => inf($msg),
    };
}

// ============================================================
//  BOT
// ============================================================
class Bot
{
    private AMFClient $amf;
    private ?float $aes_seed = null;   // Character._
    private ?string $aes_key = null;   // Character.__ (hex)
    private ?int $account_id = null;
    private ?string $sessionkey = null;
    private ?int $char_id = null;
    private int $char_lvl = 1;
    private int $char_xp = 0;
    // Atribut karakter untuk kalkulasi agility
    private int $atrrib_earth = 0;
    private int $atrrib_water = 0;
    private int $atrrib_wind = 0;
    private int $atrrib_lightning = 0;
    private bool $auto_exam = false;
    private int $kari_badge = 0;
    private bool $is_hunting = false;
    private string $hunting_boss_id = '';
    private string $hunting_msn_bg = '';
    private int $hunting_cost = 0;
    private string $bot_mode = 'farming'; // 'farming', 'hunting', 'tp_training', 'event'
    private string $mission_id = ''; // For TP Training
    private int $tp_mission_index = 0;
    private array $tp_mission_list = [];
    private int $tp_max_loop = 1;
    private int $tp_current_loop = 1;
    private int $ss_mission_index = 0;
    private array $ss_mission_list = [];
    private int $ss_max_loop = 1;
    private int $ss_current_loop = 1;
    private string $event_boss_id = ''; // 'ene_523' or 'ene_525'
    private int $event_energy = -1;
    private int $lucky_day = 15;     // custom currentLoginDay untuk multiplier Lucky Draw
    private string $sell_item_id = '';
    private int $sell_amount = 0;
    private int $sell_loop = 1;
    private bool $interrupted = false;
    private int $exchange_qty = 1;           // jumlah tukar
    private string $exchange_item_id = '';   // item ID untuk ditukar (Mode 16/tukar kunai)
    private int $scratch_times = 1;         // jumlah scratch card
    private string $scratch_card_type = 'free'; // 'free' atau 'token'
    private float $scratch_panel_id = 3.0;      // 1.0, 2.0, atau 3.0 (Tier)
    private array $use_item_list = [];            // item list mode 14: gunakan item

    private array $use_item_hash_map = [
        // key: sessionkey (optionally), value: item->hash
        // data contoh berdasarkan request contoh.
        '95bc83b931dd38d2b591791a3db4e1ba' => [
            'item515' => '8b27800fe8ed',
            'item513' => '312ce0309b84',
            'item514' => 'ead6280bf180',
        ],
        '3f0d20d8510cd260a2f8907b68c0a3d8' => [
            'item515' => '47cee0ef887e',
            'item514' => 'c18d05fe9a10',
            'item513' => '127673dc8377',
        ],
    ];
    
    // Untuk Mode 16 (Learn Single Skill)
    private string $learn_single_skill_id = '';
    private int $learn_single_skill_currency = 0; // 0=Gold, 1=Token
    
    // Untuk Mode 16 (Bloodline)
    private int $bloodline_id = 0;
    private int $bl_skill_id = 0;
    private int $bl_target_lv = 1;

    public function __construct()
    {
        $this->amf = new AMFClient(AMF_GATEWAY);

        // Setup handler Ctrl+C untuk stop dan tampilkan status akhir.
        if (function_exists('pcntl_async_signals')) {
            pcntl_async_signals(true);
            pcntl_signal(SIGINT, function () {
                $this->interrupted = true;
                wrn("=== Diterima SIGINT (Ctrl+C). Menunggu selesainya siklus saat ini, lalu tampilkan ringkasan ...");
            });
        }
    }

    // ---- Step 1: checkVersion ---------------------------------
    public function checkVersion(): bool
    {
        // NinjaZenshin no longer requires checkVersion for AES keys
        return true;
    }

    public function login(string $user, string $pass): bool
    {
        $res = $this->amf->call('SystemService.login', [
            $user,
            $pass,
            BUILD_NUM
        ]);

        file_put_contents('amf_login_res.txt', json_encode($res, JSON_PRETTY_PRINT));

        // Remove debug prints

        if (!is_array($res) || !isset($res['status'])) {
            err("Login gagal — tidak ada response.");
            return false;
        }

        // Status 1 = Success, 0 = Error
        if ($res['status'] == 1 || $res['status'] == '1') {
            // In SystemService.login, the result is an array: [account_id, account_type, account_balance]
            // and signature is the sessionkey
            if (isset($res['result']) && is_array($res['result'])) {
                $this->account_id = $res['result'][0] ?? null;
            } else {
                $this->account_id = $res['uid'] ?? null;
            }
            $this->sessionkey = $res['result'][3] ?? $res['signature'] ?? null;

            return true;
        } else {
            err("Login gagal: " . ($res['error'] ?? 'Unknown error'));
            file_put_contents('amf_login_fail_debug.txt', json_encode($res, JSON_PRETTY_PRINT));
            pp($res);
            return false;
        }
    }

    // ---- Step 3: load character (getAllCharacters → getCharacterData) -----
    public function loadChar(): bool
    {
        $res = $this->amf->call('CharacterDAO.getCharactersList', [
            $this->sessionkey
        ]);
        if (!is_array($res) || !isset($res['status']) || $res['status'] != 1) {
            err("Gagal ambil daftar karakter.");
            return false;
        }
        $rawChars = $res['result'] ?? [];
        $chars = [];
        foreach ($rawChars as $c) {
            $chars[] = [
                'char_id' => $c[0] ?? 0,
                'character_name' => $c[1] ?? 'Unknown',
                'character_level' => $c[2] ?? 1,
                'character_rank' => $c[3] ?? 1
            ];
        }

        if (empty($chars)) {
            err("Tidak ada karakter ditemukan.");
            return false;
        }

        // Tampilkan daftar karakter
        echo PHP_EOL;
        echo "  ┌─────────────────────────────────────────┐\n";
        echo "  │         Pilih Karakter                  │\n";
        echo "  ├────┬────────────────────┬───────┬────────┤\n";
        echo "  │ No │ Nama               │ Level │ Rank   │\n";
        echo "  ├────┼────────────────────┼───────┼────────┤\n";
        foreach ($chars as $i => $c) {
            $name = str_pad($c['character_name'], 18);
            $lvl = str_pad('Lv.' . $c['character_level'], 5);
            $rank = str_pad('Rank ' . $c['character_rank'], 6);
            echo "  │ [$i] │ $name │ $lvl │ $rank │\n";
        }
        echo "  └────┴────────────────────┴───────┴────────┘\n";
        echo PHP_EOL;

        $idx = CHAR_INDEX;
        if ($idx < 0) {
            echo "  Pilih [0-" . (count($chars) - 1) . "]: ";
            $input = trim(fgets(STDIN));
            $idx = is_numeric($input) ? (int) $input : 0;
        }
        if ($idx < 0 || $idx >= count($chars))
            $idx = 0;

        $chosen = $chars[$idx];
        $this->char_id = $chosen['char_id'];
        $this->char_lvl = (int) ($chosen['character_level'] ?? 1);
        $this->char_xp = (int) ($chosen['character_xp'] ?? 0);
        ok("Karakter: {$chosen['character_name']} (Lv.{$this->char_lvl})");

        $charDataRes = $this->amf->call('CharacterDAO.getCharacterById', [
            $this->sessionkey,
            $this->char_id
        ]);

        // Sometimes NinjaZenshin returns the character directly in 'result', sometimes we need to extract from array
        $res2 = is_array($charDataRes) && isset($charDataRes['result']) ? $charDataRes['result'] : $charDataRes;

        if (!is_array($res2)) {
            err("getCharacterData gagal.");
            return false;
        }

        // The Character structure is a huge mapped object / array
        $inv = $res2['character_inventory'] ?? [];
        $mats = is_array($inv) ? ($inv['char_materials'] ?? '') : '';

        $kari_badge = 0;
        if (preg_match('/material_509:(\d+)/', $mats, $m)) {
            $kari_badge = (int) $m[1];
        } else {
            // Coba lihat di format CharacterDAO.getCharacterById
            $ess = $res2['character_ninja_essence'] ?? '';
            if (preg_match_all('/\b509\b/', $ess, $m)) {
                $kari_badge = count($m[0]);
            }
        }
        $this->kari_badge = $kari_badge;

        $pts = $res2['character_points'] ?? [];
        $this->atrrib_earth = (int) ($pts['atrrib_earth'] ?? 0);
        $this->atrrib_water = (int) ($pts['atrrib_water'] ?? 0);
        $this->atrrib_wind = (int) ($pts['atrrib_wind'] ?? 0);
        $this->atrrib_lightning = (int) ($pts['atrrib_lightning'] ?? 0);
        $this->char_lvl = (int) ($res2['character_data']['character_level'] ?? $this->char_lvl);
        echo PHP_EOL;
        return true;
    }

    // ---- Step 4a: startMission --------------------------------
    public function startMission(): array|false
    {
        retry_mission_start:
        
        if ($this->is_hunting || $this->bot_mode === 'eudemon') {
            if ($this->bot_mode === 'eudemon') {
                $res = $this->amf->call('EudemonGarden.startHunting', [
                    $this->sessionkey,
                    $this->hunting_boss_id,
                    "" // Required 3rd argument (empty string) for Eudemon
                ]);
            } else {
                $res = $this->amf->call('ItemDAO.startHunting', [
                    $this->sessionkey,
                    $this->hunting_boss_id
                ]);
            }

            if (is_array($res) && isset($res['status']) && $res['status'] == 1) {
                return ['msn_id' => $this->hunting_msn_bg, 'startBattleId' => $res['startBattleId'] ?? ""];
            }

            if (is_array($res) && isset($res['status'])) {
                if ($this->bot_mode === 'eudemon' && $res['error'] === 'no_times_left') {
                    err("Gagal mulai Eudemon Garden! Jatah (Remain) Harian boss ini sudah 0 / habis.");
                    return ['fatal_error' => 'no_times_left'];
                } else {
                    wrn("startHunting gagal (error={$res['error']}). Mungkin Kari Badge tidak cukup. \n" . json_encode($res));
                }
            } else {
                wrn("startHunting: response tak terduga.");
                pp($res);
            }
            return false;
        }

        $mid = in_array($this->bot_mode, ['tp_training', 'ss_training']) ? $this->mission_id : MISSION_ID;
        if (strtolower($mid) === 'auto') {
            $mid = 'msn_' . $this->char_lvl;
        }

        $enemies_data = [
            'ene_06' => ['id' => 'ene_06', 'hp' => 9999, 'agility' => 8],
            'ene_40' => ['id' => 'ene_40', 'hp' => 200, 'agility' => 19],
            'ene_1001' => ['id' => 'ene_1001', 'hp' => 9999, 'agility' => 8],
        ];

        $missions = [
            'msn_102' => ['enemy' => 'ene_06', 'hp_mult' => 1, 'agi_mult' => 1],
            'msn_103' => ['enemy' => 'ene_06', 'hp_mult' => 1, 'agi_mult' => 1],
            'msn_104' => ['enemy' => 'ene_06', 'hp_mult' => 1, 'agi_mult' => 1],
            'msn_105' => ['enemy' => 'ene_1001', 'hp_mult' => 1, 'agi_mult' => 1],
            'msn_106' => ['enemy' => 'ene_1001', 'hp_mult' => 1, 'agi_mult' => 1],
            'msn_107' => ['enemy' => 'ene_1001', 'hp_mult' => 1, 'agi_mult' => 1],
        ];

        $enemy_str = '';
        $enemy_stat = '';
        $pagi = 50 + $this->char_lvl * 2;

        if ($this->bot_mode === 'event') {
            $enemy_str = $this->event_boss_id;
            $hp = 1;
            $agi = 3;
            $enemy_stat = "id:{$enemy_str}|hp:{$hp}|agility:{$agi}";
        } else if (isset($missions[$mid])) {
            $mission_info = $missions[$mid];
            $enemy_id = $mission_info['enemy'];
            if (isset($enemies_data[$enemy_id])) {
                $enemy_info = $enemies_data[$enemy_id];
                $hp = $enemy_info['hp'] * $mission_info['hp_mult'];
                $agi = $enemy_info['agility'] * $mission_info['agi_mult'];
                $enemy_str = $enemy_id;
                $enemy_stat = "id:{$enemy_info['id']}|hp:{$hp}|agility:{$agi}";
            }
        } else {
            preg_match('/(\d+)$/', $mid, $m);
            $mnum = (int) ($m[1] ?? 1);
            $eid = "ene_{$mnum}";
            $hp = 100 + $mnum * 10;
            $agi = 50 + $mnum * 2;
            $enemy_str = $eid;
            $enemy_stat = "id:{$mnum}|hp:{$hp}|agility:{$agi}";
        }

        if (empty($enemy_str) || empty($enemy_stat)) {
            wrn("Tidak dapat menentukan musuh untuk misi: $mid");
            return false;
        }

        if ($this->bot_mode === 'event') {
            $hash = cucsg($this->char_id . $this->event_boss_id . $enemy_stat . $pagi);
            $svc = ($this->event_boss_id === 'ene_525') ? 'AnniversaryEvent2026.startSpecialMission' : 'AnniversaryEvent2026.startBattle';
            $res = $this->amf->call($svc, [
                $this->char_id,
                $this->event_boss_id,
                $pagi,
                $enemy_stat,
                $hash,
                $this->sessionkey,
            ]);
        } else if ($this->is_hunting) {
            return false; // Handled at the top
        } else if ($this->bot_mode === 'ss_training') {
            $res = $this->amf->call("SSTraining.startSSMission", [
                $this->sessionkey,
                $mid
            ]);
            if (is_array($res) && isset($res['status']) && $res['status'] == 1) {
                return ['msn_id' => $mid, 'battle_code' => ''];
            }
        } else {
            $hash_start = cucsg($this->sessionkey . $this->char_id . $mid);
            $res = $this->amf->call("CharacterService.startMission", [
                $this->sessionkey,
                $this->char_id,
                $mid,
                $hash_start
            ]);
        }

        if (is_string($res) && strlen($res) >= 5)
            return ['msn_id' => $mid, 'battle_code' => $res];

        if ($this->bot_mode === 'event' && is_array($res) && isset($res['code'])) {
            return ['msn_id' => $mid, 'battle_code' => $res['code']];
        }

        if (is_array($res) && !empty($res['startBattleId'])) {
            return ['msn_id' => $mid, 'battle_code' => $res['startBattleId']];
        }

        if (is_array($res) && isset($res['status'])) {
            $e = $res['error'] ?? 0;

            if ($this->bot_mode === 'event' && $res['status'] != 1) {
                $err_msg = strtolower($res['result'] ?? '');
                if (strpos($err_msg, 'rate limit') !== false) {
                    wrn("Rate limited (Event) — tunggu sebentar.");
                    return false;
                } else if (strpos($err_msg, 'energy') !== false || strpos($err_msg, 'energi') !== false) {
                    err("Berhenti: Gagal memulai Event Boss. Energi habis.\nAlasan: " . ($res['result'] ?? "Unknown"));
                    die();
                } else {
                    wrn("Gagal memulai Event Boss: " . ($res['result'] ?? "Unknown Error"));
                    return false;
                }
            }

            if (in_array($this->bot_mode, ['tp_training', 'ss_training']) && $res['status'] == 2) {
                $mtipe = $this->bot_mode === 'tp_training' ? 'TP' : 'SS';
                wrn("Misi {$mtipe} {$mid} gagal/terkunci: " . ($res['result'] ?? 'unspecified'));
                if ($this->bot_mode === 'tp_training') {
                    $this->tp_mission_index++;
                    if ($this->tp_mission_index >= count($this->tp_mission_list)) {
                        ok("Semua misi TP Training yang bisa dimainkan sudah selesai!");
                        die();
                    }
                    $this->mission_id = $this->tp_mission_list[$this->tp_mission_index]['id'];
                } else {
                    $this->ss_mission_index++;
                    if ($this->ss_mission_index >= count($this->ss_mission_list)) {
                        ok("Semua misi SS Training yang bisa dimainkan sudah selesai!");
                        die();
                    }
                    $this->mission_id = $this->ss_mission_list[$this->ss_mission_index]['id'];
                }
                inf("Beralih ke misi {$mtipe} berikutnya: {$this->mission_id}");
                return ['tp_skipped' => true];
            }
            if ($e == 429 || $e === 'rate_limited' || $e === 'cooldown') {
                wrn("Rate limited / Cooldown - tunggu 10 detik...");
                sleep(10);
                goto retry_mission_start;
            } elseif ($e == 666) {
                wrn("Session invalid, akan re-login.");
            } else {
                wrn("startMission gagal (error=$e)");
                pp($res);
            }
        } else {
            wrn("startMission: response tak terduga.");
            var_dump($res);
            file_put_contents('tp_error.txt', @json_encode($res));
        }
        return false;
    }

    // ---- Step 4a.5: S-Grade Fast Farming ----------------------
    public function finishSGradeMission(string $mission_id = 'msn250'): int|false
    {
        $itemUsed = [];
        $data_string = $mission_id . "0" . "";

        $salt = "Vmn34aAciYK00Hen26nT01";
        $loc3 = $data_string . $salt . $this->sessionkey;
        $hexChar = substr($this->sessionkey, 1, 1);
        $loc4 = hexdec($hexChar);
        $loc5 = sha1($loc3);
        $hash = substr($loc5, $loc4, 12);

        $res = $this->amf->call('SLevelMission.finishMission', [
            $this->sessionkey,
            $mission_id,
            $itemUsed,
            0,
            $hash
        ]);

        if (is_array($res) && isset($res['status']) && $res['status'] == 1) {
            $acquiredXp = $res['update_inventory']['xp'] ?? 0;
            $acquiredGold = $res['update_inventory']['gold'] ?? 0;
            return (int) $acquiredXp;
        }

        wrn("Gagal finishSGradeMission: " . json_encode($res));
        return false;
    }

    // ---- Step 4b: finishMission -------------------------------
    public function finishMission(array $bd): int|false
    {
        if ($this->is_hunting || $this->bot_mode === 'eudemon') {
            $boss_id = $this->hunting_boss_id;
            $startBattleId = $bd['startBattleId'] ?? "";

            $signature = cucsg($boss_id . "|0|,0");
            $jsonStr = '{"battles":[],"version":"2.4.9"}';
            $battleFlowVer = "1";
            $hashObj = cucsg($battleFlowVer . $startBattleId . $jsonStr);
            $eventArr = [null, 0];

            if ($this->bot_mode === 'eudemon') {
                $hash = cucsg($battleFlowVer . $startBattleId . '{"battleFlow": []}');
                $res = $this->amf->call('EudemonGarden.finishHunting', [
                    $this->sessionkey,
                    $boss_id,                 // roomId in AS3 is the 12-char hash
                    "",                       // itemUsedInBattle
                    1,                        // isWin Status (1)
                    "",                       // huntingHash
                    $battleFlowVer,           // battleFlowLogver
                    $startBattleId,           // startBattleId
                    '{"battleFlow": []}',     // jsonStr2
                    $hash                     // hash
                ]);
            } else {
                $res = $this->amf->call('ItemDAO.getBossReward', [
                    $this->sessionkey,
                    $signature,
                    $boss_id,
                    0,
                    $eventArr,
                    $battleFlowVer,
                    $startBattleId,
                    $jsonStr,
                    $hashObj
                ]);
            }

            if (is_array($res) && isset($res['status']) && $res['status'] == 1) {
                $this->kari_badge -= $this->hunting_cost;
                $score = $res['score'][$this->char_id] ?? 0;
                return (int) $score;
            }
            wrn("finishHunting gagal: " . json_encode($res));
            return false;
        }

        $mid = $bd['msn_id'];
        $bcode = $bd['battle_code'] ?? '';
        $dmg = 5000 + rand(0, 3000);
        $extra = base64_encode(json_encode([
            'status' => ['wind' => 0, 'fire' => 0, 'lightning' => 0, 'water' => 0, 'earth' => 5],
            'items' => ['weapon' => '', 'set' => '', 'back_item' => '', 'accessory' => ''],
            '____' => [],
            'bytes' => ['_' => 8388608, '__' => 11434773, '___' => '', '____' => $this->aes_seed ?? 1, '_____' => 8388608, '______' => 11434773],
        ]));

        if ($this->bot_mode === 'event') {
            $dmg = 500000;
            $hash = cucsg($this->char_id . $this->event_boss_id . $bcode . $dmg . $extra);
            $svc = ($this->event_boss_id === 'ene_525') ? 'AnniversaryEvent2026.finishSpecialMission' : 'AnniversaryEvent2026.finishBattle';
            $res = $this->amf->call($svc, [
                $this->char_id,
                $this->event_boss_id,
                $bcode,
                $dmg,
                $hash,
                $extra,
                $this->sessionkey,
            ]);
        } else if ($this->bot_mode === 'ss_training') {
            $hash = cucsg($mid . "0");
            $res = $this->amf->call('SSTraining.finishSSMission', [
                $this->sessionkey,
                $mid,
                [], // itemUsedInBattle
                0,  // isWin (0 = Success)
                $hash
            ]);
            if (is_array($res) && isset($res['status']) && $res['status'] == 1) {
                $res['xp_gained'] = $res['update_inventory']['xp'] ?? 0;
                $res['xp'] = $res['update_inventory']['xp'] ?? $this->char_xp;
                $res['level'] = $res['update_inventory']['level'] ?? $this->char_lvl;
            }
        } else {
            $startBattleId = $bcode;
            $xp = rand(50000,55000);
            $gold = rand(2000,3000);
            $logver = "1";
            $loc13 = json_encode(['battles' => []]);
            $loc12 = cucsg($logver . $startBattleId . $loc13);

            $itemUsed = [];
            $wpn_id = 0;
            $wpn_lvl = 0;
            $loc10 = 0;
            $stateStr = $loc10 . cucsg($xp . $gold);
            $param7 = md5($stateStr);
            $param4 = $mid;
            $param5 = 0;
            $str_arr = $this->sessionkey . ',' . $this->char_id . ',' . $this->char_lvl . ',' . $xp . ',' . $gold . ',,' . $wpn_id . ',' . $wpn_lvl . ',' . $param4 . ',' . $param5 . ',' . $param7;
            $loc11 = cucsg($str_arr);

            $args = [
                $this->sessionkey,
                $this->char_id,
                $this->char_lvl,
                $xp,
                $gold,
                $itemUsed,
                $wpn_id,
                $wpn_lvl,
                $param4,
                $loc11,
                $loc10,
                $param5,
                $param7,
                $logver,
                $startBattleId,
                $loc13,
                $loc12
            ];

            $res = $this->amf->call("CharacterService.updateCharacter", $args);
            if (is_array($res) && isset($res['status']) && $res['status'] == 1) {
                if (!isset($res['xp_gained']))
                    $res['xp_gained'] = $xp;
            }
        }
        if (!is_array($res) || !isset($res['status'])) {
            wrn("finishMission — tidak ada response.");
            pp($res);
            return false;
        }
        if ($res['status'] == 1) {
            if ($this->is_hunting) {
                // Fetch updated badge count from server
                $hData = $this->amf->call('HuntingHouse.getData', [$this->char_id, $this->sessionkey]);
                if (is_array($hData) && isset($hData['material'])) {
                    $this->kari_badge = (int) $hData['material'];
                }
            }
            $prev_lvl = $this->char_lvl;
            $this->char_lvl = $res['level'] ?? $this->char_lvl;

            $new_xp = (int) ($res['xp'] ?? $this->char_xp);
            $xp_gained = isset($res['xp_gained']) ? $res['xp_gained'] : max(0, $new_xp - $this->char_xp);
            $this->char_xp = $new_xp;

            return $xp_gained;
        }
        wrn("finishMission gagal (status={$res['status']})");
        pp($res);
        return false;
    }

    // Normalisasi Item ID untuk mode auto sell dan buy.
    // User bisa input angka langsung (misal 123) dan otomatis jadi wpn123.
    private function normalizeItemId(string $item_id): string
    {
        $item_id = trim($item_id);
        if ($item_id === '') {
            return '';
        }
        // Bila hanya angka (misalnya dari request user), anggap wpn<ID>
        if (preg_match('/^\d+$/', $item_id)) {
            $item_id = ltrim($item_id, '0');
            if ($item_id === '') {
                $item_id = '0';
            }
            return 'wpn' . $item_id;
        }
        return $item_id;
    }

    // ---- Step 4c: Auto Sell Item -----------------------------
    // Return values:
    //   1 = sold successfully
    //   0 = item tidak dimiliki lagi / no stock
    //  -1 = error lain (coba ulang?)
    public function sellItem(string $item_id, int $amount): int
    {
        $item_id = $this->normalizeItemId($item_id);
        $hash_sell = cucsg($this->sessionkey . '1');

        $res = $this->amf->call('CharacterDAO.sellItem', [
            $this->sessionkey,
            $item_id,
            $hash_sell,
            $amount
        ]);

        if (is_array($res) && isset($res['status'])) {
            if ($res['status'] == 1) {
                ok("Berhasil menjual $amount x $item_id !");
                return 1;
            }

            $msg = strtolower((string)($res['error'] ?? $res['result'] ?? ''));
            if (strpos($msg, 'not owned') !== false || strpos($msg, 'not enough') !== false || strpos($msg, 'not_have') !== false || strpos($msg, 'no item') !== false || strpos($msg, 'no stock') !== false || strpos($msg, 'insufficient') !== false || strpos($msg, 'not exist') !== false) {
                wrn("Item $item_id sudah tidak dimiliki lagi. Hentikan auto-sell.");
                return 0;
            }

            if (strpos($msg, 'rate limit') !== false || strpos($msg, 'rate_limited') !== false || strpos($msg, 'cooldown') !== false || strpos($msg, '429') !== false) {
                wrn("Rate limited saat jual item: $item_id. Tunggu sebentar sebelum retry.");
                return 2;
            }

            err("Gagal menjual item: " . ($res['error'] ?? $res['result'] ?? 'Unknown Error'));
            pp($res);
            return -1;
        }

        err("sellItem — tidak ada response valid.");
        pp($res);
        return -1;
    }

    // ---- Mode 14: Use Item (BloodlineService.useTalentPill) ------
    // Return status:
    //  1 = success
    //  0 = item not owned / no stock
    //  2 = rate limited
    // -1 = invalid hash after all attempts
    // -2 = unknown fail
    
    /**
     * Fetch item hash dari server melalui BloodlineService.getItems()
     * ini dibutuhkan karena hash tidak bisa dikalkulasi di client
     */
    private function fetchItemHashFromServer(string $item_id): ?string
    {
        $res = $this->amf->call('BloodlineService.getItems', [
            $this->sessionkey
        ]);
        
        if (is_array($res) && isset($res['items']) && is_array($res['items'])) {
            foreach ($res['items'] as $item) {
                if (is_array($item) && ($item['id'] ?? null) === $item_id) {
                    if (isset($item['hash'])) {
                        return $item['hash'];
                    }
                }
            }
        }
        return null;
    }
    
    public function useItem(string $item_desc): int
    {
        $item_desc = trim($item_desc);
        $explicit_hash = null;

        if (preg_match('/^([^:=]+)[:=]([0-9a-f]{12})$/i', $item_desc, $m)) {
            $item_id = trim($m[1]);
            $explicit_hash = strtolower($m[2]);
        } else {
            $item_id = $item_desc;
        }

        $item_id = $this->normalizeItemId($item_id);

        $hash_candidates = [];
        if ($explicit_hash) {
            $hash_candidates[] = $explicit_hash;
        }

        if (isset($this->use_item_hash_map[$this->sessionkey][$item_id])) {
            $hash_candidates[] = $this->use_item_hash_map[$this->sessionkey][$item_id];
        }
        
        // Coba fetch hash dari server
        $server_hash = $this->fetchItemHashFromServer($item_id);
        if ($server_hash) {
            inf("Mendapat hash dari server: $server_hash");
            $hash_candidates[] = $server_hash;
        }

        $auto_candidates = [
            substr(sha1($this->sessionkey . $item_id), 0, 12),
            substr(sha1($item_id . $this->sessionkey), 0, 12),
            substr(sha1($this->sessionkey . '|' . $item_id), 0, 12),
            substr(sha1($item_id . '|' . $this->sessionkey), 0, 12),
            substr(sha1($item_id), 0, 12),
            substr(sha1($this->sessionkey), 0, 12),
            substr(sha1($this->sessionkey . $item_id . 'bloodline'), 0, 12),
            substr(sha1('BloodlineService.useTalentPill' . $this->sessionkey . $item_id), 0, 12),
        ];

        foreach ($auto_candidates as $h) {
            if (!in_array($h, $hash_candidates)) {
                $hash_candidates[] = $h;
            }
        }

        $got_invalid_hash = false;

        foreach ($hash_candidates as $hash) {
            $res = $this->amf->call('BloodlineService.useTalentPill', [
                $this->sessionkey,
                $item_id,
                $hash
            ]);

            if (is_array($res) && isset($res['status'])) {
                if ($res['status'] == 1) {
                    ok("Berhasil pakai $item_id (hash: $hash)");
                    return 1;
                }

                $errMsg = strtolower((string)($res['error'] ?? $res['result'] ?? ''));

                if (strpos($errMsg, 'not enough') !== false || strpos($errMsg, 'not owned') !== false || strpos($errMsg, 'not_have') !== false || strpos($errMsg, 'no item') !== false) {
                    wrn("Item $item_id sudah habis/tidak dimiliki lagi.");
                    return 0;
                }

                if (strpos($errMsg, 'rate limit') !== false || strpos($errMsg, 'rate_limited') !== false || strpos($errMsg, 'cooldown') !== false || strpos($errMsg, '429') !== false) {
                    wrn("Rate limited saat pakai $item_id. Tunggu 10 detik dan coba lagi.");
                    sleep(10);
                    return 2;
                }

                if (strpos($errMsg, 'invalid_hash') !== false) {
                    $got_invalid_hash = true;
                    inf("Try hash $hash gagal: " . json_encode($res));
                    continue;
                }

                inf("Try hash $hash gagal: " . json_encode($res));
                // jika error lain, lanjut ke hash berikutnya
                continue;
            }

            inf("Try hash $hash gagal: response tidak valid");
        }

        if ($got_invalid_hash) {
            err("Gagal pakai $item_id karena semua hash candidate invalid.");
            return -1;
        }

        err("Gagal pakai $item_id: respons tidak valid / unknown.");
        return -2;
    }

    // ---- Step 5: Auto Exam (Level 20/40) ------------------------
    public function doExam($eName = 'Chunin', string $difficulty = 'easy')
    {
        // Parameter check based on Char Lvl
        if ($this->char_lvl >= 80) {
            $eName = 'Sennin';
        } elseif ($this->char_lvl >= 60 && $this->char_lvl < 80) {
            $eName = 'SpecialJounin';
        } elseif ($this->char_lvl >= 40 && $this->char_lvl < 60) {
            $eName = 'Jounin';
        } elseif ($this->char_lvl >= 20 && $this->char_lvl < 40) {
            $eName = 'Chunin';
        } else {
            echo "Level kurang untuk mengambil Ujian apapun (Butuh minimal Lv.20).\n";
            return false;
        }

        echo "\nMulai Eksekusi Ujian $eName Exam ({$difficulty})...\n";

        $missions = [];
        if ($eName === 'Chunin') {
            // Easy: msn55-59 | Hard: msn60-64 (perkiraan, sesuai game)
            $easy = ['msn55', 'msn56', 'msn57', 'msn58', 'msn59'];
            $hard = ['msn60', 'msn61', 'msn62', 'msn63', 'msn64'];
            $missions = $difficulty === 'hard' ? $hard : $easy;
        } elseif ($eName === 'Jounin') {
            // Easy: msn132-136 | Hard: msn137-141 (perkiraan)
            $easy = ['msn132', 'msn133', 'msn134', 'msn135', 'msn136'];
            $hard = ['msn137', 'msn138', 'msn139', 'msn140', 'msn141'];
            $missions = $difficulty === 'hard' ? $hard : $easy;
        } elseif ($eName === 'SpecialJounin') {
            // Easy: msn200-212 | Hard: msn213-225 (perkiraan)
            $easy = ["msn200", "msn205", "msn202", "msn206", "msn203", "msn207", "msn204", "msn208", "msn201", "msn209", "msn210", "msn211", "msn212"];
            $hard = ["msn213", "msn218", "msn215", "msn219", "msn216", "msn220", "msn217", "msn221", "msn214", "msn222", "msn223", "msn224", "msn225"];
            $missions = $difficulty === 'hard' ? $hard : $easy;
        } elseif ($eName === 'Sennin') {
            $easy = ["msn250","msn252","msn249","msn253","msn248","msn254","msn247","msn255","msn251","msn256","msn257","msn258"];
            $hard = ["msn266","msn259","msn267","msn260","msn268","msn261","msn270","msn262","msn269","msn263","msn264","msn265"];
            $missions = $difficulty === 'hard' ? $hard : $easy;
        }

        if (empty($missions)) {
            echo "Belum support tipe ujian $eName saat ini!\n";
            return false;
        }

        foreach ($missions as $mid) {
            echo "- Mengeksekusi stage $mid...\n";
            $hash_start = cucsg($this->sessionkey . $this->char_id . $mid);

            // Loop until startMission doesn't return cooldown
            $retryCount = 0;
            while (true) {
                $res_start = $this->amf->call("CharacterService.startMission", [
                    $this->sessionkey,
                    $this->char_id,
                    $mid,
                    $hash_start
                ]);

                if (!is_array($res_start) || empty($res_start['startBattleId'])) {
                    $err = $res_start['error'] ?? 'unknown';
                    if ($err === 'cooldown' || $err === 'rate_limited') {
                        $retryCount++;
                        if ($retryCount > 6) {
                            echo "  [!] Udah nunggu kelamaan (lebih dari 1 menit) tapi tetap cooldown. Skip...\n";
                            break; // Give up after ~1 minute
                        }
                        echo "  [!] Kena cooldown server. Nunggu 5 detik sebelum retry...\n";
                        sleep(5);
                        continue; // try again in the while loop
                    } else {
                        echo "  [!] Gagal memulai $mid (branch ujian tertutup atau error: $err). Coba cabang lain...\n";
                        break; // break the while-retry loop, but we will `continue` the outer foreach loop below
                    }
                } else {
                    // Success!
                    break;
                }
            }

            if (!is_array($res_start) || empty($res_start['startBattleId'])) {
                continue; // failed to start even after retries, skip processing this mission
            }

            $startBattleId = $res_start['startBattleId'];
            $logver = "1";
            $loc13 = json_encode(['battles' => []]);
            $loc12 = cucsg($logver . $startBattleId . $loc13);

            $xp = 112;
            $gold = 100;
            if (in_array($mid, ['msn132', 'msn133', 'msn134'])) {
                $xp = 0;
                $gold = 0;
            }
            if (in_array($mid, ['msn200', 'msn201', 'msn202', 'msn203', 'msn204', 'msn205'])) {
                $xp = 0;
                $gold = 0;
            }

            $itemUsed = [];
            $wpn_id = 0;
            $wpn_lvl = 0;

            $loc10 = 0;
            $stateStr = $loc10 . cucsg($xp . $gold);
            $param7 = md5($stateStr);

            $param4 = $mid;
            $param5 = 0;

            $str_arr = $this->sessionkey . ',' . $this->char_id . ',' . $this->char_lvl . ',' . $xp . ',' . $gold . ',,' . $wpn_id . ',' . $wpn_lvl . ',' . $param4 . ',' . $param5 . ',' . $param7;
            $loc11 = cucsg($str_arr);

            $args = [
                $this->sessionkey,
                $this->char_id,
                $this->char_lvl,
                $xp,
                $gold,
                $itemUsed,
                $wpn_id,
                $wpn_lvl,
                $param4,
                $loc11,
                $loc10,
                $param5,
                $param7,
                $logver,
                $startBattleId,
                $loc13,
                $loc12
            ];

            $res_update = $this->amf->call("CharacterService.updateCharacter", $args);

            if (is_array($res_update) && isset($res_update['status']) && $res_update['status'] == 1) {
                echo "  [+] $mid selesai secara legitimasi!\n";
            } else {
                echo "  [-] Gagal di $mid. Response: " . print_r($res_update, true) . "\n";
            }
            sleep(12); // PENTING: rate limit server
        }

        echo "\nUjian $eName Selesai Dieksekusi!\n";

        if ($eName === 'SpecialJounin') {
            echo "Untuk Special Jounin, abang mungkin perlu klaim manual di UI buat milih Kelas Skill (misal Heavy Attack dsb).\n";
        }

        echo "Silakan refresh game di browser untuk melihat Rank dan cek status!\n";
        return true;
    }

    // ---- Learn All Skills (sampai max level karakter) ---------
    /**
     * Learn semua skill element tertentu sampai max level yang bisa dipelajari
     * (dibatasi level karakter saat ini).
     *
     * AMF call: CharacterDAO.trainSkill(sessionkey, skillId, updateSequence, paymentType)
     *   - sessionkey: token sesi
     *   - skillId: "skill62", "skill63", dst (dari payload network tab)
     *   - updateSequence: integer counter yang naik setiap call (anti-replay)
     *   - paymentType: "" = gold, "fk" = FD Kunai, null = Token
     *
     * Skill ID dari NinjaSage/NinjaZenshin (terlihat dari payload Network Tab):
     *   Wind dimulai dari skill61 (Wind Cannon = skill61)
     *   Tiap element punya ~35 skill (5 halaman × 7 skill).
     *   Bot akan coba semua ID dalam range, skip yang error/sudah dipelajari.
     */
    private int $update_seq = 1; // sequence counter untuk AMF trainSkill

    public function learnAllSkills(int $start, int $end, string $label = 'Skill'): void
    {
        // Tidak ada hardcode range lagi — user input langsung dari Network Tab
        $learned = 0;
        $skipped = 0;
        $failed  = 0;

        inf("Mulai belajar skill [$label] (Lv.{$this->char_lvl})");
        inf("Mencoba skill ID range: skill{$start} hingga skill{$end}...");
        inf("Pembayaran: Gold only. Skill yang butuh Token akan di-SKIP otomatis.");

        for ($num = $start; $num <= $end; $num++) {
            $skill_id = 'skill' . $num;

            // AMF call: CharacterDAO.trainSkill(sessionkey, skillId, updateSequence)
            // 3 args tanpa paymentType = gold-only path
            $res = $this->amf->call('CharacterDAO.trainSkill', [
                $this->sessionkey,
                $skill_id,
                $this->update_seq++
            ]);

            if (!is_array($res)) {
                wrn("Skill $skill_id: tidak ada response dari server. Skip.");
                $skipped++;
                sleep(5);
                continue;
            }

            if (isset($res['status']) && $res['status'] == 1) {
                // ⚠️ SAFETY: cek apakah response mengandung token/crystal yang berkurang!
                $res_str = json_encode($res);
                $token_spent  = $res['crystal_spent'] ?? $res['token_spent'] ??
                                ($res['result']['crystal_spent'] ?? $res['result']['token_spent'] ?? 0);
                $crystal_used = (int) $token_spent;
                $token_in_res = stripos($res_str, 'crystal_spent') !== false ||
                                stripos($res_str, 'token_spent')   !== false;

                if ($crystal_used > 0 || $token_in_res) {
                    err("⛔ BAHAYA: Skill $skill_id nyedot TOKEN (crystal=$crystal_used)! Bot berhenti.");
                    err("Response: " . substr($res_str, 0, 300));
                    break;
                }

                $gold_spent = $res['result']['gold_spent'] ?? $res['gold'] ?? '?';
                ok("Skill $skill_id berhasil dipelajari! (Gold: $gold_spent)");
                $learned++;
                sleep(5);
            } else {
                $err_msg = $res['error'] ?? ($res['message'] ?? 'no error info');
                $is_learned   = stripos((string)$err_msg, 'learned')     !== false ||
                                stripos((string)$err_msg, 'already')     !== false ||
                                stripos((string)$err_msg, 'have')        !== false;
                $is_lv_err    = stripos((string)$err_msg, 'level')       !== false ||
                                stripos((string)$err_msg, 'lv')          !== false;
                $is_gold_err  = stripos((string)$err_msg, 'gold')        !== false ||
                                stripos((string)$err_msg, 'insufficient') !== false;
                $is_not_found = stripos((string)$err_msg, 'not found')   !== false ||
                                stripos((string)$err_msg, 'invalid')     !== false;
                $is_token_err = stripos((string)$err_msg, 'token')       !== false ||
                                stripos((string)$err_msg, 'crystal')     !== false ||
                                stripos((string)$err_msg, 'premium')     !== false ||
                                stripos((string)$err_msg, 'emblem')      !== false;

                if ($is_learned) {
                    inf("Skill $skill_id sudah dipelajari. Skip.");
                    $skipped++;
                } elseif ($is_token_err) {
                    wrn("Skill $skill_id butuh Token/Crystal. SKIP (aman, tidak dibeli).");
                    $skipped++;
                } elseif ($is_lv_err) {
                    wrn("Skill $skill_id: level tidak cukup. Skip.");
                    $skipped++;
                } elseif ($is_gold_err) {
                    err("Gold tidak cukup. Menghentikan Learn Skill.");
                    break;
                } elseif ($is_not_found) {
                    $skipped++;
                } else {
                    wrn("Skill $skill_id gagal: $err_msg");
                    $failed++;
                }
                sleep(5);
            }
        }

        echo "\n";
        ok("Learn Skill selesai! Berhasil: $learned | Skip: $skipped | Gagal: $failed");
        inf("Refresh game di browser untuk melihat skill yang sudah dipelajari.");
    }

    // ---- Daily Stamp (Auto Absen) ----------------------------
    /**
     * Auto stamp absensi harian sampai target day.
     * Endpoint dari Network Tab: NewDailyRewardStamp2017.getStatus
     * Endpoint stamp: NewDailyRewardStamp2017.doStamp (coba juga Gashapon.claimDailyLogin)
     */
    public function dailyStamp(int $target_day): void
    {
        // Step 1: Cek current stamp day dari server
        inf("Mengambil status absensi dari server...");
        $status = $this->amf->call('NewDailyRewardStamp2017.getStatus', [$this->sessionkey]);

        $current_day = 0;
        if (is_array($status) && isset($status['status']) && $status['status'] == 1) {
            $current_day = (int) ($status['current_day'] ?? $status['day'] ?? $status['stamp_day'] ?? 0);
            ok("Status absensi: Day $current_day");
            wrn("Response: " . json_encode($status));
        } else {
            $err = $status['error'] ?? 'no response';
            wrn("getStatus gagal: $err. Asumsikan mulai dari day 0.");
        }

        if ($current_day >= $target_day) {
            ok("Sudah di day $current_day, sudah mencapai target ($target_day). Tidak ada yang perlu di-stamp.");
            return;
        }

        $stamped = 0;
        inf("Stamping dari day $current_day ke day $target_day...");

        for ($day = $current_day + 1; $day <= $target_day; $day++) {
            inf("Stamp day $day...");

            // Coba endpoint utama: NewDailyRewardStamp2017.doStamp
            $res = $this->amf->call('NewDailyRewardStamp2017.doStamp', [$this->sessionkey]);

            if (!is_array($res)) {
                // Coba fallback: Gashapon.claimDailyLogin
                $res = $this->amf->call('Gashapon.claimDailyLogin', [$this->sessionkey]);
            }

            if (is_array($res) && isset($res['status']) && $res['status'] == 1) {
                $new_day = $res['current_day'] ?? $res['day'] ?? $day;
                ok("Stamp day $new_day berhasil!");
                $stamped++;
            } else {
                $err = $res['error'] ?? ($res['message'] ?? 'unknown error');
                $already = stripos((string)$err, 'already') !== false ||
                           stripos((string)$err, 'stamped') !== false ||
                           stripos((string)$err, 'today') !== false;
                if ($already) {
                    wrn("Day $day sudah di-stamp hari ini. Tidak bisa skip hari — harus tunggu besok.");
                    break;
                }
                wrn("Stamp day $day gagal: $err");
                wrn("Response: " . json_encode($res));
                break;
            }
            sleep(3);
        }

        echo "\n";
        ok("Daily Stamp selesai! Total distamp: $stamped hari.");
        inf("Refresh game untuk melihat hari absensi terbaru.");
    }

    // ---- Mode 16: Auto Tukar Kunai (Bypass / Tanpa Kunai) -------
    public function autoTukarKunai(): void
    {
        inf("Mengambil daftar reward Invite Friend dari server...");

        // Ambil info reward dari server
        $res = $this->amf->call('InviteFriendDAO.getInviteRewardInfo', [$this->sessionkey]);

        $rewardList = [];

        if (is_array($res) && isset($res['status']) && $res['status'] == 1) {
            $rawRewards = $res['result'] ?? $res['reward_list'] ?? [];
            if (is_array($rawRewards)) {
                foreach ($rawRewards as $rw) {
                    if (is_array($rw)) {
                        $rewardList[] = $rw;
                    }
                }
            }
            ok("Berhasil ambil data reward. Ditemukan " . count($rewardList) . " item.");
        } else {
            // Fallback: coba getInviteInfo
            wrn("getInviteRewardInfo gagal, mencoba getInviteInfo...");
            $res2 = $this->amf->call('InviteFriendDAO.getInviteInfo', [$this->sessionkey]);
            if (is_array($res2)) {
                $rawRewards = $res2['reward_list'] ?? $res2['result'] ?? [];
                if (is_array($rawRewards)) {
                    foreach ($rawRewards as $rw) {
                        if (is_array($rw)) {
                            $rewardList[] = $rw;
                        }
                    }
                }
                ok("Ditemukan " . count($rewardList) . " item dari getInviteInfo.");
            }
        }

        // Jika reward list kosong, tampilkan item hardcoded yang umum
        if (empty($rewardList)) {
            wrn("Tidak bisa ambil daftar dari server. Pakai daftar item hardcoded.");
            $rewardList = [
                ['item_id' => 'wpn1',      'item_name' => 'Weapon 1 (wpn1)',          'kunai_cost' => 100],
                ['item_id' => 'scroll1',   'item_name' => 'Scroll 1 (scroll1)',        'kunai_cost' => 200],
                ['item_id' => 'pet1',      'item_name' => 'Pet 1 (pet1)',              'kunai_cost' => 500],
                ['item_id' => 'skill1',    'item_name' => 'Skill 1 (skill1)',          'kunai_cost' => 300],
                ['item_id' => 'talent1',   'item_name' => 'Talent 1 (talent1)',        'kunai_cost' => 150],
                ['item_id' => 'wpn1001',   'item_name' => 'Weapon New (wpn1001)',      'kunai_cost' => 800],
                ['item_id' => 'set1',      'item_name' => 'Clothing Set 1 (set1)',     'kunai_cost' => 400],
                ['item_id' => 'backitem1', 'item_name' => 'Back Item 1 (backitem1)',   'kunai_cost' => 250],
                ['item_id' => 'custom',    'item_name' => 'Masukkan Item ID Manual',   'kunai_cost' => 0],
            ];
        } else {
            // Tambah opsi manual di akhir
            $rewardList[] = ['item_id' => 'custom', 'item_name' => 'Masukkan Item ID Manual', 'kunai_cost' => 0];
        }

        // Tampilkan menu pilihan item
        echo PHP_EOL;
        echo "  ┌─────────────────────────────────────────────────────┐\n";
        echo "  │       Pilih Item yang Mau Ditukar (Kunai)           │\n";
        echo "  ├───┬───────────────────────────────────┬─────────────┤\n";
        echo "  │ # │ Item                              │ Kunai Cost  │\n";
        echo "  ├───┼───────────────────────────────────┼─────────────┤\n";
        foreach ($rewardList as $i => $rw) {
            $iname = str_pad($rw['item_name'] ?? ($rw['item_id'] ?? 'unknown'), 33);
            $icost = str_pad((string)($rw['kunai_cost'] ?? '?'), 11);
            echo "  │ [$i] │ $iname │ $icost │\n";
        }
        echo "  └───┴───────────────────────────────────┴─────────────┘\n";
        echo "  Pilih nomor item [0-" . (count($rewardList) - 1) . "]: ";
        $choice = trim(fgets(STDIN));
        $cidx = is_numeric($choice) ? (int)$choice : 0;
        if (!isset($rewardList[$cidx])) $cidx = 0;

        $chosen = $rewardList[$cidx];

        // Pilihan manual
        if (($chosen['item_id'] ?? '') === 'custom') {
            echo "  Masukkan Item ID (contoh: wpn123, skill61, set2) : ";
            $manualId = trim(fgets(STDIN));
            if (empty($manualId)) {
                err("Item ID tidak boleh kosong!");
                return;
            }
            $chosen['item_id']   = $manualId;
            $chosen['item_name'] = "Manual: $manualId";
        }

        echo "  Berapa kali tukar item ini? (contoh: 1, default: 1): ";
        $qtyIn = trim(fgets(STDIN));
        $this->exchange_qty     = is_numeric($qtyIn) && $qtyIn > 0 ? (int)$qtyIn : 1;
        $this->exchange_item_id = $chosen['item_id'];

        inf("Memulai Auto Tukar Kunai — item: [{$this->exchange_item_id}] x{$this->exchange_qty}");
        wrn("Mode BYPASS: request dikirim langsung tanpa validasi saldo kunai di client!");

        $success = 0;
        $fail    = 0;

        for ($i = 1; $i <= $this->exchange_qty; $i++) {
            inf("Tukar #{$i}/{$this->exchange_qty}: {$this->exchange_item_id}...");

            // Coba service utama: InviteFriendDAO.exchangeItem
            $res = $this->amf->call('InviteFriendDAO.exchangeItem', [
                $this->sessionkey,
                $this->exchange_item_id,
            ]);

            // Fallback: InviteFriendDAO.convertKunai
            if (!is_array($res) || !isset($res['status'])) {
                $res = $this->amf->call('InviteFriendDAO.convertKunai', [
                    $this->sessionkey,
                    $this->exchange_item_id,
                    1,
                ]);
            }

            // Fallback 2: InviteFriendDAO.claimReward
            if (!is_array($res) || !isset($res['status'])) {
                $res = $this->amf->call('InviteFriendDAO.claimReward', [
                    $this->sessionkey,
                    $this->exchange_item_id,
                ]);
            }

            if (is_array($res) && isset($res['status']) && $res['status'] == 1) {
                $kunai_left = $res['kunai'] ?? $res['kunai_remain'] ?? $res['result']['kunai'] ?? '?';
                ok("Tukar #{$i} BERHASIL! Item: {$this->exchange_item_id} | Sisa Kunai: $kunai_left");
                $success++;
            } else {
                $errMsg = $res['error'] ?? $res['message'] ?? json_encode($res);
                err("Tukar #{$i} GAGAL: $errMsg");
                inf("Raw response: " . substr(json_encode($res), 0, 200));
                $fail++;
                // Jika error soal stok kunai, hentikan loop
                if (stripos((string)$errMsg, 'not enough') !== false ||
                    stripos((string)$errMsg, 'insufficient') !== false) {
                    wrn("Kunai tidak cukup di server. Menghentikan loop.");
                    break;
                }
            }

            if ($i < $this->exchange_qty) sleep(2);
        }

        echo "\n";
        ok("Auto Tukar Kunai selesai! Berhasil: $success | Gagal: $fail");
        if ($success > 0) {
            inf("Buka game dan cek inventory untuk melihat item yang berhasil ditukar.");
        }
    }

    // ---- Mode 15: Auto Buy Item -----------
    public function autoBuyItem(string $item_id, int $amount = 1): void
    {
        $sk = $this->sessionkey;
        $res = $this->amf->call('CharacterDAO.buyItem', [$sk, $item_id, $amount]);

        if (is_array($res) && isset($res['status']) && $res['status'] == 1) {
            ok("Berhasil membeli {$amount} x {$item_id} !");
        } else {
            $errMsg = $res['error'] ?? $res['message'] ?? 'Unknown error';
            err("Gagal membeli item: {$errMsg}");
            inf("Raw response: " . json_encode($res, JSON_UNESCAPED_UNICODE));
        }
    }

    // ---- Mode 13: Auto Scratch (Free / Token, Bypass Check) ------
    /**
     * Auto scratch card — support cardType 'free' (gratis) atau 'token' (berbayar).
     * Bypass validasi client-side, kirim langsung ke RouletteService.scratchCard.
     *
     * Hash formula (dari ClientLibrary.as → getHash):
     *   loc4 = hexdec(sessionkey[1])
     *   hash = sha1(cardType + salt + sessionkey).substr(loc4, 12)
     *
     * Args: [sessionkey, cardType, 3.0, hash]
     */
    private function parseScratchReward(mixed $res): string
    {
        if (!is_array($res)) return (string)$res;

        // Format flat: reward_type + reward_amount langsung di root response
        // Contoh: {"status":"1","reward_type":"GOLD","reward_amount":5000,...}
        $rtype  = $res['reward_type']   ?? $res['type']   ?? '';
        $ramount = $res['reward_amount'] ?? $res['amount'] ?? '';

        if (!empty($rtype) && $ramount !== '') {
            $label = match(strtoupper((string)$rtype)) {
                'GOLD'   => "Gold",
                'TOKEN'  => "Token",
                'TP'     => "TP Point",
                'CRYSTAL','EMBLEM' => "Emblem/Crystal",
                'WEAPON' => "Senjata (ID: {$ramount})",
                'BACK'   => "Aksesori Punggung (ID: {$ramount})",
                'SET'    => "Pakaian Set (ID: {$ramount})",
                'ACCESSORY' => "Aksesori (ID: {$ramount})",
                'PET'    => "Pet (ID: {$ramount})",
                'SKILL'  => "Skill (ID: {$ramount})",
                'ITEM'   => "Item (ID: {$ramount})",
                default  => ucfirst(strtolower($rtype)) . " (ID/Qty: {$ramount})",
            };
            // Untuk tipe yang nilainya quantity (bukan ID), tampilkan "x amount"
            $qty_types = ['GOLD','TOKEN','TP','CRYSTAL','EMBLEM'];
            if (in_array(strtoupper((string)$rtype), $qty_types)) {
                return "{$label} x" . number_format((int)$ramount);
            }
            return $label;
        }

        // Format nested: field 'reward' berisi object/array
        $reward = $res['reward'] ?? $res['result'] ?? $res['rewards'] ?? null;

        if ($reward === null) {
            $parts = [];
            foreach (['item_id','item_name','item','gold','emblem','token','crystal'] as $f) {
                if (isset($res[$f]) && $res[$f] !== '' && $res[$f] !== 0) {
                    $parts[] = "{$f}: {$res[$f]}";
                }
            }
            return empty($parts) ? json_encode($res, JSON_UNESCAPED_UNICODE) : implode(' | ', $parts);
        }

        if (is_string($reward)) return $reward;

        if (is_array($reward)) {
            $items = isset($reward[0]) ? $reward : [$reward];
            $lines = [];
            foreach ($items as $rw) {
                if (!is_array($rw)) { $lines[] = (string)$rw; continue; }
                $name   = $rw['item_name'] ?? $rw['name'] ?? '';
                $id     = $rw['item_id']   ?? $rw['id']   ?? '';
                $qty    = $rw['quantity']  ?? $rw['amount'] ?? $rw['qty'] ?? '';
                $type   = $rw['type']      ?? $rw['reward_type'] ?? '';
                $gold   = $rw['gold']      ?? '';
                $emblem = $rw['emblem']    ?? $rw['crystal'] ?? '';

                $desc = '';
                if (!empty($name))   $desc .= $name;
                elseif (!empty($id)) $desc .= $id;
                elseif (!empty($type)) $desc .= ucfirst($type);
                else $desc .= json_encode($rw, JSON_UNESCAPED_UNICODE);

                if ($qty !== '')    $desc .= " x{$qty}";
                if ($gold !== '')   $desc .= " (Gold: {$gold})";
                if ($emblem !== '') $desc .= " (Emblem: {$emblem})";
                $lines[] = $desc;
            }
            return implode(', ', $lines);
        }

        return json_encode($reward, JSON_UNESCAPED_UNICODE);
    }

    public function autoScratch(int $times, string $card_type = 'free', float $panel_id = 3.0): void
    {
        $label = ($card_type === 'token') ? 'Token (Berbayar)' : 'Free (Gratis)';
        inf("Memulai Auto Scratch [{$label}] [Tier: {$panel_id}] — {$times}x ...");
        wrn("Mode BYPASS: request dikirim langsung tanpa validasi saldo di client!");

        $salt = 'Vmn34aAciYK00Hen26nT01';
        $sk   = $this->sessionkey;
        $loc4 = (int) hexdec(substr($sk, 1, 1));
        $hash = substr(sha1($card_type . $salt . $sk), $loc4, 12);

        inf("Card Type : {$card_type}");
        inf("Hash      : {$hash} (loc4={$loc4})");

        // Coba ambil saldo token dari data karakter
        $cost_per_scratch = ($card_type === 'token') ? 5 : 0; // T5 per kartu
        $local_token      = null;
        $local_free       = null;

        $statusRes = $this->amf->call('RouletteService.getScratchCardData', [$sk]);
        if (is_array($statusRes) && ($statusRes['status'] ?? 0) == 1) {
            $local_token = isset($statusRes['token'])       ? (int)$statusRes['token']       :
                          (isset($statusRes['token_balance']) ? (int)$statusRes['token_balance'] :
                          (isset($statusRes['emblem'])        ? (int)$statusRes['emblem']        :
                          (isset($statusRes['crystal'])       ? (int)$statusRes['crystal']       : null)));
            $local_free  = isset($statusRes['free_remain']) ? (int)$statusRes['free_remain'] :
                          (isset($statusRes['free_token'])    ? (int)$statusRes['free_token']    :
                          (isset($statusRes['daily_remain'])  ? (int)$statusRes['daily_remain']  : null));
        }

        if ($card_type === 'token' && $local_token === null) {
            $charRes = $this->amf->call('CharacterDAO.getCharacterById', [$sk, $this->char_id]);
            $charData = is_array($charRes) ? ($charRes['result'] ?? $charRes) : null;
            if (is_array($charData)) {
                $local_token = $charData['character_data']['token'] ?? $charData['character_points']['token'] ?? $charData['token'] ?? null;
            }
        }

        if ($card_type === 'token') {
            if ($local_token === null) {
                echo "  Masukkan saldo Token kamu saat ini (lihat di game, contoh: 2000): ";
                $tok_input = trim(fgets(STDIN));
                $local_token = is_numeric($tok_input) && (int)$tok_input >= 0 ? (int)$tok_input : null;
            }

            if ($local_token !== null) {
                ok("Saldo Token awal : \033[33m" . number_format($local_token) . " Token\033[0m");
                inf("Biaya per scratch: {$cost_per_scratch}T | Estimasi total: " . ($cost_per_scratch * $times) . "T");
            }
        } elseif ($card_type === 'free') {
            if ($local_free !== null) {
                ok("Sisa Free Scratch: \033[33m{$local_free}\033[0m");
            } else {
                wrn("Tidak bisa mengambil sisa Free Scratch dari server.");
            }
        }
        echo "\n";

        $success       = 0;
        $fail          = 0;
        $reward_log    = [];
        $total_token   = 0;
        $token_per_tier= [1 => 0, 2 => 0, 3 => 0];
        $token_events  = [];
        $reward_history= [];

        $tiers_to_run = [];
        if (in_array((int)$panel_id, [1,2,3], true)) {
            for ($t = (int)$panel_id; $t <= 3; $t++) {
                $tiers_to_run[] = $t;
            }
        } else {
            $tiers_to_run = [0]; // random mode
        }

        $tier_index = 0;
        $total_tiers = count($tiers_to_run);
        foreach ($tiers_to_run as $tier) {
            $tier_index++;
            if ($this->interrupted) {
                wrn("Ctrl+C terdeteksi: berhenti sebelum memulai panel selanjutnya.");
                break;
            }

            $tier_label = $tier === 0 ? 'Random' : "Tier {$tier}";
            inf("Mulai sequence scratch {$tier_label} sebanyak {$times} kali...");

            for ($i = 1; $i <= $times; $i++) {
                if ($this->interrupted) {
                    wrn("Ctrl+C terdeteksi: menghentikan scratch dan menampilkan ringkasan akhir...");
                    break 2;
                }

                if ($card_type === 'token' && $local_token !== null) {
                    $sisa_label = "| Saldo: \033[33m~" . number_format($local_token) . " Token\033[0m";
                } elseif ($card_type === 'free' && $local_free !== null) {
                    $sisa_label = "| Sisa Free: \033[33m~{$local_free}\033[0m";
                } else {
                    $sisa_label = '';
                }
                inf("Scratch #{$i}/{$times} ({$tier_label}) {$sisa_label}...");

                $service = ($this->char_lvl > 20) ? 'RouletteService.scratchCardAtfer20Level' : 'RouletteService.scratchCard';
                $current_panel = ($tier === 0) ? (float)rand(1, 3) : (float)$tier;

                $res = $this->amf->call($service, [
                    $sk, $card_type, $current_panel, $hash,
                ]);

                if (is_array($res) && isset($res['status']) && $res['status'] == 1) {
                    $reward_str    = $this->parseScratchReward($res);
                    $reward_type   = strtoupper((string)($res['reward_type'] ?? ''));
                    $reward_amount = (int)($res['reward_amount'] ?? 0);

                    if ($card_type === 'token' && $local_token !== null) {
                        $local_token -= $cost_per_scratch;
                        if ($reward_type === 'TOKEN') {
                            $local_token += $reward_amount;
                        }
                        $sisa_info = "Sisa Token: \033[33m~" . number_format($local_token) . " Token\033[0m (estimasi)";
                    } elseif ($card_type === 'free' && $local_free !== null) {
                        $local_free = max(0, $local_free - 1);
                        $sisa_info = "Sisa Free: \033[33m~{$local_free}\033[0m (estimasi)";
                    } else {
                        $sisa_info = "Sisa: tidak bisa dihitung (server tidak return balance)";
                    }

                    if ($reward_type === 'TOKEN') {
                        $total_token += $reward_amount;
                        $tier_key = (int)$current_panel;
                        if (isset($token_per_tier[$tier_key])) {
                            $token_per_tier[$tier_key]++;
                        }
                        inf("  🎉 Mendapat TOKEN di Tier {$tier_key}! Nomor scratch: #{$i}");
                    }

                    ok("[#{$i}] ✔ BERHASIL!");
                    inf("  Reward  : \033[33m{$reward_str}\033[0m");
                    inf("  {$sisa_info}");

                    $reward_log[] = "#{$i} (tier {$tier_label}): " . $reward_str;

                    // Simpan history reward
                    $reward_history[] = [
                        'tier' => $tier,
                        'tier_label' => $tier_label,
                        'index' => $i,
                        'reward_type' => $reward_type,
                        'reward' => $reward_str,
                        'amount' => $reward_amount,
                    ];

                    // Jika token, catat detail event dan konteks sekelilingnya
                    if ($reward_type === 'TOKEN') {
                        $last3 = array_slice($reward_history, max(0, count($reward_history) - 4), 3);
                        $token_events[] = [
                            'tier' => $tier,
                            'tier_label' => $tier_label,
                            'index' => $i,
                            'reward' => $reward_str,
                            'amount' => $reward_amount,
                            'prev_context' => $last3,
                        ];
                    }

                    $success++;
                } else {
                    $errMsg = $res['error'] ?? $res['message'] ?? json_encode($res);
                    err("[#{$i}] ✘ GAGAL: {$errMsg}");
                    inf("  Raw: " . substr(json_encode($res, JSON_UNESCAPED_UNICODE), 0, 250));
                    $fail++;

                    $errStr = strtolower((string)$errMsg);
                    if (str_contains($errStr, 'not enough') || str_contains($errStr, 'insufficient') ||
                        str_contains($errStr, 'no free')    || str_contains($errStr, 'no token')     ||
                        str_contains($errStr, 'out of')) {
                        wrn("Saldo habis. Berhenti.");
                        break 2;
                    }
                }

                echo "\n";
                if ($i < $times) usleep(1500000);
            }

            if ($this->interrupted) {
                break;
            }

            // Setelah satu sequence panel selesai, beri jeda 10 detik sebelum lanjut panel berikutnya
            if ($tier_index < $total_tiers) {
                inf("Selesai {$tier_label}. Menunggu 10 detik untuk mencegah rate limit sebelum lanjut panel selanjutnya...");
                sleep(10);
            }
        }

        echo "  " . str_repeat("─", 52) . "\n";
        ok("Auto Scratch [{$label}] selesai! Berhasil: {$success} | Gagal: {$fail}");
        if ($total_token > 0) {
            inf("Total Token didapat: \033[33m" . number_format($total_token) . " Token\033[0m");
            inf("Frekuensi Token per Tier:");
            foreach ($token_per_tier as $tier => $count) {
                inf("  Tier {$tier}: {$count} kali");
            }
        }
        if (!empty($reward_log)) {
            inf("Rekap Reward:");
            foreach ($reward_log as $log) {
                inf("  " . $log);
            }
        }

        // Analisis tambahan untuk kondisi RNG token / tier
        if (!empty($token_events)) {
            inf("Analisis Token Event (transisi panel):");
            $transitions = [];
            $last_tier = null;
            foreach ($token_events as $idx => $te) {
                if ($last_tier !== null) {
                    $transitions[] = "{$last_tier} -> {$te['tier']}";
                }
                $last_tier = $te['tier'];
            }
            $transition_counts = array_count_values($transitions);
            foreach ($transition_counts as $tr => $count) {
                inf("  {$tr}: {$count} kali");
            }

            // detail token events
            inf("Token events (tier, urutan, dan konteks reward sebelumnya):");
            foreach ($token_events as $te) {
                $prev_desc = [];
                foreach ($te['prev_context'] as $prev) {
                    $prev_desc[] = "t{$prev['tier']}:{$prev['reward_type']}";
                }
                $prev_context = empty($prev_desc) ? 'none' : implode(', ', $prev_desc);
                inf("  #{$te['index']} [Tier {$te['tier']}] token={$te['amount']} prev=[{$prev_context}]");
            }

            $after_item_count = 0;
            foreach ($token_events as $te) {
                if (!empty($te['prev_context'])) {
                    $p = end($te['prev_context']);
                    if (strpos(strtoupper($p['reward']), 'ITEM') !== false || strpos(strtoupper($p['reward']), 'WP') !== false) {
                        $after_item_count++;
                    }
                }
            }
            inf("Token yang diperoleh setelah reward item tertentu (bisa 'ITEM'/'WP'): {$after_item_count} kali");
        }
        inf("Buka game dan cek inventory untuk melihat hasil scratch card.");
    }

    private function printInterruptStatus(string $context = ''): void
    {
        $mode = $this->bot_mode;
        $msg = "\n=== BOT DIBERHENTIKAN MANUAL (Ctrl+C) ===\n";
        if ($context !== '') $msg .= "Context: $context\n";
        $msg .= "Mode saat ini: {$mode}\n";

        if ($mode === 'scratch_free') {
            $msg .= "(Hanya scratch mode saja yang bisa memberi statistik token otomatis.)\n";
        }

        $msg .= "Status interupsi: stop saat siklus berikutnya.\n";
        $msg .= "=========================================\n";
        echo $msg;
    }

    // ---- Mode 14: Auto Learn Skill Set (by Element) -----------
    /**
     * Fitur Auto Learn Skill Set (Bypass atau dengan Wisdom Scroll)
     *
     * @param string $element  Elemen skill ('wind', 'fire', 'lightning', 'earth', 'water')
     * @param bool   $bypass   True = tanpa item503, me-loop manual CharacterDAO.trainSkill (0 cost, instan di NinjaZhensin)
     */
    public function autoLearnSkillSet(string $element, bool $bypass = false): void
    {
        $sk   = $this->sessionkey;
        $salt = 'Vmn34aAciYK00Hen26nT01';
        $loc4 = hexdec(substr($sk, 1, 1));
        
        if (!$bypass) {
            // Hash = sha1('item503' + salt + sk).substr(loc4, 12)
            $hash = substr(sha1('item503' . $salt . $sk), (int)$loc4, 12);

            inf("Auto Learn Skill Set (Dengan Scroll) — Element: {$element}");
            inf("Hash: {$hash}");

            // Call learnFullSkillSet (Butuh item503 di tas)
            $res = $this->amf->call('CharacterDAO.learnFullSkillSet', [
                $sk,
                'item503',
                $element,
                $hash,
            ]);

            if (is_array($res) && isset($res['status']) && $res['status'] == 1) {
                $learned = $res['learn_skill_id'] ?? [];
                if (is_array($learned) && count($learned) > 0) {
                    $skill_names = implode(', ', array_map(fn($id) => 'skill' . $id, $learned));
                    ok("Berhasil learn skill [{$element}]! Skills learned: {$skill_names}");
                } else {
                    ok("Berhasil! Response: " . json_encode($res, JSON_UNESCAPED_UNICODE));
                }
            } else {
                $errMsg = $res['error'] ?? $res['message'] ?? 'Unknown error';
                err("Gagal Learn Skill [{$element}]: {$errMsg}");
                inf("Pastikan Anda memiliki Wisdom Scroll (item503). Jika tidak punya, pilih mode bypass (n).");
                inf("Raw response: " . substr(json_encode($res, JSON_UNESCAPED_UNICODE), 0, 400));
            }
        } else {
            // BYPASS MANUAL LOOP (NinjaZhensin mengizinkan manual training gratis tanpa delay)
            inf("Auto Learn Skill Set (Bypass Wisdom Scroll) — Element: {$element}...");
            
            $skills = [];
            switch ($element) {
                case 'wind':
                    $skills = ["skill13","skill16","skill6","skill17","skill29","skill30","skill45","skill46","skill52","skill39","skill69","skill67","skill74","skill82","skill85","skill92","skill97","skill140","skill102","skill161","skill146","skill123","skill112","skill118","skill151","skill156","skill203","skill171","skill285","skill126","skill166","skill178","skill287","skill215","skill319","skill314","skill329","skill324","skill625"];
                    break;
                case 'fire':
                    $skills = ["skill10","skill20","skill28","skill11","skill19","skill18","skill21","skill47","skill53","skill36","skill70","skill65","skill75","skill79","skill86","skill93","skill98","skill141","skill103","skill162","skill147","skill130","skill113","skill117","skill152","skill157","skill204","skill172","skill234","skill127","skill167","skill179","skill236","skill216","skill320","skill315","skill325","skill330","skill629"];
                    break;
                case 'lightning': // Lighting in AS3 constants
                    $skills = ["skill1","skill38","skill14","skill26","skill5","skill15","skill27","skill49","skill54","skill35","skill71","skill66","skill76","skill83","skill87","skill94","skill100","skill142","skill104","skill163","skill148","skill135","skill114","skill119","skill153","skill158","skill205","skill173","skill302","skill125","skill168","skill180","skill304","skill316","skill217","skill321","skill331","skill326","skill633"];
                    break;
                case 'earth':
                    $skills = ["skill12","skill34","skill7","skill31","skill32","skill44","skill48","skill50","skill55","skill59","skill72","skill63","skill77","skill80","skill88","skill95","skill99","skill143","skill105","skill164","skill149","skill120","skill115","skill132","skill154","skill159","skill206","skill174","skill251","skill128","skill169","skill181","skill253","skill218","skill322","skill327","skill317","skill332","skill637"];
                    break;
                case 'water':
                    $skills = ["skill9","skill24","skill22","skill33","skill23","skill58","skill25","skill40","skill51","skill56","skill60","skill73","skill64","skill78","skill84","skill81","skill89","skill96","skill110","skill101","skill144","skill111","skill106","skill165","skill150","skill196","skill133","skill116","skill197","skill121","skill155","skill160","skill207","skill198","skill175","skill268","skill129","skill199","skill170","skill182","skill200","skill270","skill323","skill318","skill219","skill371","skill328","skill333","skill372","skill641"];
                    break;
            }

            $success_cnt = 0;
            $fail_cnt = 0;
            
            foreach ($skills as $i => $skill_id) {
                echo "  -> Belajar " . str_pad($skill_id, 10, ' ', STR_PAD_RIGHT) . "\r";
                $res = $this->amf->call('CharacterDAO.trainSkill', [$sk, $skill_id, 0, ""]);
                
                if (is_array($res) && isset($res['status']) && $res['status'] == 1) {
                    $success_cnt++;
                } else {
                    $fail_cnt++;
                }
                
                usleep(100000); // 100ms
            }
            
            echo "                                    \r"; // clear line
            echo "\n";
            ok("Bypass Wisdom Scroll selesai untuk Elemen {$element}!");
            inf("Berhasil dilatih: {$success_cnt} skill");
            inf("Gagal/Sudah pernah dilatih/Level kurang: {$fail_cnt} skill");
        }
    }

    // ---- Mode 17: Unflag / Unban -----------
    /**
     * Coba unflag/unsuspend karakter — root cause: Error 1100
     * "Your character has been disabled due to suspicious activity."
     */
    public function unbanned(): void
    {
        $sk  = $this->sessionkey;
        $cid = $this->char_id;

        // --- Step 1: Cek akun login ---
        inf("Memeriksa status akun...");
        $lr = $this->amf->call('SystemService.login', [NS_USERNAME, NS_PASSWORD, BUILD_NUM]);
        if (is_array($lr) && ($lr['status'] ?? 0) == 1) {
            ok("✅ Akun login OK (tidak di-ban di level akun).");
        } elseif (is_array($lr) && ($lr['status'] ?? -1) == 0) {
            $bi = $lr['ban_info'] ?? [];
            err("⛔ Akun di-BAN! Alasan: " . ($bi['reason'] ?? $lr['error'] ?? '?'));
            inf("Raw: " . json_encode($bi, JSON_UNESCAPED_UNICODE));
            echo "\n";
        }

        // --- Step 2: Cek karakter via getCharacterById ---
        inf("Memeriksa status karakter (char_id={$cid})...");
        $cd = $this->amf->call('CharacterDAO.getCharacterById', [$sk, $cid]);

        $char_err = $cd['error'] ?? null;
        $char_st  = $cd['status'] ?? null;
        $char_msg = $cd['error_message'] ?? null;

        if ($char_err === '1100' || $char_err === 1100) {
            err("⛔ ERROR 1100 TERKONFIRMASI pada karakter (char_id={$cid})!");
            wrn("Pesan : " . ($char_msg ?? 'Your character has been disabled due to suspicious activity.'));
            wrn("Status: {$char_st} | Error: {$char_err}");
            echo "\n";
            inf("Karakter di-suspend karena bot/suspicious activity terdeteksi server.");
            inf("Bot bisa bypass karena akses AMF langsung, tapi web game tidak bisa load.");
            echo "\n";
        } elseif ($char_st == 1) {
            ok("✅ Karakter TIDAK di-suspend (status=1). Error 1100 sudah hilang.");
            ok("Coba refresh browser game.");
            return;
        } else {
            wrn("Status karakter: st={$char_st}, err={$char_err}");
            inf("Raw: " . substr(json_encode($cd, JSON_UNESCAPED_UNICODE), 0, 300));
            echo "\n";
        }

        // --- Step 3: Coba endpoint enable/unsuspend karakter ---
        inf("Mencoba endpoint unsuspend/enable karakter...");

        $endpoints = [
            ['CharacterDAO.enableCharacter',       [$sk, $cid]],
            ['CharacterDAO.unsuspendCharacter',    [$sk, $cid]],
            ['CharacterDAO.activateCharacter',     [$sk, $cid]],
            ['CharacterDAO.clearSuspension',       [$sk, $cid]],
            ['CharacterDAO.removeSuspension',      [$sk, $cid]],
            ['CharacterDAO.clearError',            [$sk, $cid]],
            ['CharacterDAO.resetSuspension',       [$sk, $cid]],
            ['CharacterDAO.enableCharacter',       [$sk]],
            ['CharacterService.enableCharacter',   [$sk, $cid]],
            ['CharacterService.unsuspendCharacter',[$sk, $cid]],
            ['CharacterService.activateCharacter', [$sk, $cid]],
            ['CharacterService.removeSuspension',  [$sk, $cid]],
            ['CharacterService.enableCharacter',   [$sk]],
            ['SystemService.enableCharacter',      [$sk, $cid]],
            ['SystemService.unsuspendCharacter',   [$sk, $cid]],
            ['SystemService.activateCharacter',    [$sk, $cid]],
        ];

        foreach ($endpoints as [$svc, $args]) {
            $res      = $this->amf->call($svc, $args);
            $not_found = is_array($res) && isset($res['code']) &&
                         strpos($res['code'], 'NOT_FOUND') !== false;
            if ($not_found || $res === null) continue;

            if (is_array($res) && isset($res['status']) && $res['status'] == 1) {
                ok("✅ BERHASIL unsuspend via {$svc}!");
                ok("Refresh browser game untuk verifikasi.");
                if (!empty($res['result'])) inf("Detail: " . json_encode($res['result'], JSON_UNESCAPED_UNICODE));
                return;
            } else {
                $errMsg = $res['error'] ?? $res['message'] ?? $res['result'] ?? 'Error';
                wrn("{$svc} → GAGAL: {$errMsg}");
            }
        }

        // --- Step 4: Panduan manual ---
        echo "\n";
        err("⛔ Tidak ada endpoint unsuspend karakter yang tersedia via API.");
        echo "\n";
        wrn("╔══════════════════════════════════════════════════════════╗");
        wrn("║  ROOT CAUSE: Error 1100 — Character Suspended            ║");
        wrn("╠══════════════════════════════════════════════════════════╣");
        wrn("║  'disabled due to suspicious activity' = bot detected.   ║");
        wrn("║  Bot masih bisa jalan (bypass AMF), web TIDAK bisa.      ║");
        wrn("║                                                           ║");
        wrn("║  → Minta developer/admin unsuspend karakter di DB:       ║");
        wrn("║                                                           ║");
        wrn("║  UPDATE characters                                        ║");
        wrn("║    SET is_suspended=0, suspend_reason=NULL,              ║");
        wrn("║        error_code=NULL                                    ║");
        wrn("║    WHERE char_id=" . str_pad((string)$cid, 40) . "║");
        wrn("╚══════════════════════════════════════════════════════════╝");
    }

    // ---- Mode 16: Learn Single Skill -----------
    public function learnSingleSkill(string $skill_id, int $currency_type): void
    {
        $sk = $this->sessionkey;
        $curr_name = ($currency_type === 1) ? 'Token' : 'Gold';
        inf("Memproses belajar Skill: {$skill_id} dengan {$curr_name}...");

        if ($currency_type === 1) {
            // token/crystal path
            $res = $this->amf->call('CharacterDAO.trainSkill', [$sk, $skill_id, 0, null]);
        } else {
            // gold path
            $res = $this->amf->call('CharacterDAO.trainSkill', [$sk, $skill_id, 0]);
        }

        if (is_array($res) && isset($res['status']) && $res['status'] == 1) {
            ok("Berhasil learn skill: {$skill_id}! (Status OK dari server)");
            return;
        }

        $errMsg = $res['error'] ?? $res['message'] ?? 'Unknown error';

        $attemptedBuy = false;

        // Fallback 1: jika mode token/gold gagal karena skill NotAvailable/NotFound,
        // coba kebalikan mode trainSkill (Gold vs Token)
        if (stripos((string)$errMsg, 'skill_not_available') !== false ||
            stripos((string)$errMsg, 'skill_not_found') !== false) {
            if ($currency_type === 1) {
                inf("Skill {$skill_id} tidak tersedia di trainSkill Token; coba trainSkill Gold...");
                $resGold = $this->amf->call('CharacterDAO.trainSkill', [$sk, $skill_id, 0]);
                if (is_array($resGold) && isset($resGold['status']) && $resGold['status'] == 1) {
                    ok("Berhasil learn skill: {$skill_id} via trainSkill Gold!");
                    return;
                }
                $errMsg = $resGold['error'] ?? $resGold['message'] ?? $errMsg;
            } else {
                inf("Skill {$skill_id} tidak tersedia di trainSkill Gold; coba trainSkill Token...");
                $resToken = $this->amf->call('CharacterDAO.trainSkill', [$sk, $skill_id, 0, null]);
                if (is_array($resToken) && isset($resToken['status']) && $resToken['status'] == 1) {
                    ok("Berhasil learn skill: {$skill_id} via trainSkill Token!");
                    return;
                }
                $errMsg = $resToken['error'] ?? $resToken['message'] ?? $errMsg;
            }

            inf("Fallback trainSkill kedua gagal: {$errMsg} — coba buyItem...");
            $buyRes = $this->amf->call('CharacterDAO.buyItem', [$sk, $skill_id, 1]);
            $attemptedBuy = true;
            if (is_array($buyRes) && isset($buyRes['status']) && $buyRes['status'] == 1) {
                ok("Berhasil beli skill: {$skill_id} via buyItem!");
                return;
            }
            $buyErr = $buyRes['error'] ?? $buyRes['message'] ?? 'Unknown error';

            if (stripos((string)$buyErr, 'invalid_item') !== false) {
                inf("buyItem invalid_item; coba API SkillPackageLimit.buySkillLimit (skill package) ...");
                $skill_num = preg_match('/^skill(\d+)$/', $skill_id, $m) ? $m[1] : null;
                if ($skill_num !== null) {
                    $buyPkgRes = $this->amf->call('SkillPackageLimit.buySkillLimit', [$sk, $skill_num]);
                    if (is_array($buyPkgRes) && isset($buyPkgRes['status']) && $buyPkgRes['status'] == 1) {
                        ok("Berhasil beli skill: {$skill_id} via SkillPackageLimit.buySkillLimit ({$skill_num})!");
                        return;
                    }
                    inf("SkillPackageLimit.buySkillLimit response: " . json_encode($buyPkgRes, JSON_UNESCAPED_UNICODE));
                    $buyErr .= ' | buySkillLimit error=' . ($buyPkgRes['error'] ?? $buyPkgRes['message'] ?? 'no_msg');
                } else {
                    inf("Tidak bisa parse skill number dari {$skill_id} untuk buySkillLimit.");
                }

                inf("buyItem invalid_item; coba panggil trainSkill Gold sekali lagi sebagai fallback final...");
                $retryResGold = $this->amf->call('CharacterDAO.trainSkill', [$sk, $skill_id, 0]);
                if (is_array($retryResGold) && isset($retryResGold['status']) && $retryResGold['status'] == 1) {
                    ok("Berhasil learn skill: {$skill_id} via trainSkill Gold setelah buyItem invalid_item dan buySkillLimit!");
                    return;
                }
                $buyErr .= ' | retry trainSkill Gold result=' . ($retryResGold['error'] ?? $retryResGold['message'] ?? 'no_msg');
            }

            err("Gagal beli skill {$skill_id}: {$buyErr}");
            inf("Raw response (buyItem): " . json_encode($buyRes, JSON_UNESCAPED_UNICODE));
            return;
        }

        if (!$attemptedBuy) {
            err("Gagal Learn Skill {$skill_id}: {$errMsg}");
            inf("Raw response: " . json_encode($res, JSON_UNESCAPED_UNICODE));
        }
    }

    // ---- MAIN LOOP --------------------------------------------
    public function run(): void
    {
        $w = 48;
        $line = "─";
        echo "\n  ╔" . str_repeat($line, $w) . "╗\n";
        echo "  ║" . str_pad("  🥷 NinjaSage ATM EXP Bot", $w + 7) . "║\n";
        echo "  ╠" . str_repeat($line, $w) . "╣\n";
        echo "  ║ " . str_pad("  Akun    : " . NS_USERNAME, $w - 1) . "║\n";
        echo "  ║ " . str_pad("  Mission : " . MISSION_ID, $w - 1) . "║\n";
        echo "  ║ " . str_pad("  Loops   : " . (MAX_LOOPS ?: 'Infinite'), $w - 1) . "║\n";
        echo "  ╚" . str_repeat($line, $w) . "╝\n\n";

        inf("Menghubungkan ke server...");
        if (!$this->checkVersion())
            return;
        ok("Server tersambung.");

        inf("Login sebagai '" . NS_USERNAME . "'...");
        if (!$this->login(NS_USERNAME, NS_PASSWORD))
            return;
        ok("Login berhasil.");

        if (!$this->loadChar())
            return;

        echo "\n  ┌─────────────────────────────────────────┐\n";
        echo "  │         Pilih Mode Bot                  │\n";
        echo "  ├─────────────────────────────────────────┤\n";
        $menus = [
            1  => 'EXP Farming Saja',
            2  => 'Langsung Eksekusi Ujian & Keluar',
            3  => 'Hunting House',
            4  => 'Quest TP/SS Daily',
            5  => 'Eudemon Garden',
            6  => 'Misi SS',
            7  => 'Skip Quest TP',
            8  => 'Custom Skip Quest',
            9  => 'Auto Sell Item',
            10 => 'Event Boss (Kill ene_XXX)',
            11 => 'Buy Skill by ID (Single)',
            12 => 'Claim Once Gift (Spesial Event)',
            13 => 'Auto Scratch Card (Free / Token)',
            14 => 'Use Item (BloodlineService.useTalentPill)',
        ];
        foreach ($menus as $key => $value) {
            echo "  │ [$key] " . str_pad($value, 35) . " │\n";
        }
        echo "  └─────────────────────────────────────────┘\n";
        echo "  Pilih Mode [1-17]: ";
        $mode_input = trim(fgets(STDIN));
        $mode = is_numeric($mode_input) ? (int) $mode_input : 1;

        if (!isset($menus[$mode])) {
            err("Pilihan salah!");
            return;
        }

        if ($mode === 13) {
            // Sub-menu: pilih jenis scratch
            echo "\n  ┌─────────────────────────────────────────┐\n";
            echo "  │         Pilih Jenis Scratch Card        │\n";
            echo "  ├─────────────────────────────────────────┤\n";
            echo "  │ [1] Free  (Scratch Gratis Harian)       │\n";
            echo "  │ [2] Token (Scratch Berbayar / Token)    │\n";
            echo "  └─────────────────────────────────────────┘\n";
            echo "  Pilih [1/2]: ";
            $scratch_type_input = trim(fgets(STDIN));
            $this->scratch_card_type = ($scratch_type_input === '2') ? 'token' : 'free';

            $label_type = ($this->scratch_card_type === 'token') ? 'Token (Berbayar)' : 'Free (Gratis)';
            echo "  Pilih Panel/Tier ID (1, 2, 3, atau 0 untuk Random. Default: 3): ";
            $panel_input = trim(fgets(STDIN));
            if ($panel_input === '') {
                $this->scratch_panel_id = 3.0;
            } else {
                $this->scratch_panel_id = (float)$panel_input;
            }

            $tier_label = ($this->scratch_panel_id == 0) ? 'Random' : $this->scratch_panel_id;
            echo "  Berapa kali scratch [{$label_type}] [Tier: {$tier_label}]? (contoh: 10, default: 1): ";
            $input_scratch = trim(fgets(STDIN));
            $this->scratch_times = is_numeric($input_scratch) && $input_scratch > 0 ? (int)$input_scratch : 1;
            $this->bot_mode = 'scratch_free';
            inf("Memulai Mode Auto Scratch [{$label_type}] [Tier: {$tier_label}] ({$this->scratch_times}x) — bypass check...");
        } elseif ($mode === 14) {
            echo "  Masukkan Item-Item yang mau dipakai (pisah koma/ titik/ whitespace, contoh: item515,item513.item514) : ";
            $input_items = trim(fgets(STDIN));
            if (empty($input_items)) {
                err("Daftar item tidak boleh kosong!");
                return;
            }
            // Split by comma, dot, semicolon, whitespace
            $raw_items = preg_split('/[\s,;.]+/', $input_items, -1, PREG_SPLIT_NO_EMPTY);
            $items = [];
            foreach ($raw_items as $token) {
                $token = trim($token);
                if ($token === '') continue;
                // allow explicit hash syntax item:hash or item=hash
                if (preg_match('/^([^:=]+)[:=]([0-9a-f]{12})$/i', $token, $m)) {
                    $items[] = strtolower($m[1]) . ':' . strtolower($m[2]);
                } else {
                    $items[] = strtolower($token);
                }
            }
            if (empty($items)) {
                err("Daftar item valid tidak ditemukan!");
                return;
            }
            $this->use_item_list = $items;
            $this->bot_mode = 'use_item';
            inf("Memulai Mode Use Item: " . implode(', ', $this->use_item_list));
        } elseif ($mode === 2) {
            inf("Memulai Mode Ujian Eksekusi Langsung...");
            echo "  Pilih Kesulitan [easy/hard] (default: easy): ";
            $input_diff = strtolower(trim(fgets(STDIN)));
            $exam_diff = ($input_diff === 'hard' || $input_diff === 'h') ? 'hard' : 'easy';
            inf("Kesulitan dipilih: {$exam_diff}");
            while ($this->doExam('', $exam_diff)) {
                sleep(1);
            }
            ok("Proses ujian selesai. Silakan cek akun Anda di game!");
            return;
        } elseif ($mode === 3) {
            $this->is_hunting = true;
            $this->bot_mode = 'hunting';
            inf("Memulai Mode Hunting House...");

            inf("Fetching data Hunting House dari server...");
            $hData = $this->amf->call('ItemDAO.getCharacterHuntingList', [$this->sessionkey]);
            if (is_array($hData) && isset($hData['hunting_cost'])) {
                $this->hunting_cost = (int) $hData['hunting_cost'];
            } else {
                wrn("Gagal mendapatkan daftar Hunting House.");
                $this->hunting_cost = 5; // default fallback
            }

            ok("Jumlah Kari Badge : {$this->kari_badge}");

            $bosses = [
                3 => ['name' => 'Zone 2: Battle Turtle (Easy)', 'id' => 'enemy83'],
                4 => ['name' => 'Zone 3: Mutoh & Turtle (Hard)', 'id' => 'enemy89,enemy155'],
                5 => ['name' => 'Zone 4: Battle Turtle (Hard)', 'id' => 'enemy83,enemy84'],
                6 => ['name' => 'S-Class Boss (Emblem)', 'id' => 'enemy91'],
                7 => ['name' => 'Custom Boss (Input Manual)', 'id' => 'custom'],
            ];

            echo "  ┌─────────────────────────────────────────┐\n";
            echo "  │         Pilih Boss Hunting House        │\n";
            echo "  ├─────────────────────────────────────────┤\n";
            foreach ($bosses as $i => $b) {
                echo "  │ [$i] " . str_pad($b['name'], 35) . " │\n";
            }
            echo "  └─────────────────────────────────────────┘\n";
            echo "  Pilih ID [3/4/5/6/7]: ";
            $boss_input = trim(fgets(STDIN));
            $b_idx = is_numeric($boss_input) ? (int) $boss_input : 3;
            if (!isset($bosses[$b_idx]))
                $b_idx = 3;

            if ($b_idx == 6) {
                $this->hunting_cost = 0; // S-Class Emblem boss is free
            }

            if ($this->kari_badge < $this->hunting_cost) {
                err("Kari Badge tidak cukup! Butuh {$this->hunting_cost}.");
                return;
            }

            if ($bosses[$b_idx]['id'] === 'custom') {
                echo "  Masukkan ID Boss (contoh: enemy106, enemy155) : ";
                $this->hunting_boss_id = trim(fgets(STDIN));
                $this->hunting_msn_bg = $bosses[$b_idx]['name'];
                inf("Memilih Custom Boss ({$this->hunting_boss_id})");
            } else {
                $this->hunting_boss_id = $bosses[$b_idx]['id'];
                $this->hunting_msn_bg = $bosses[$b_idx]['name'];
                inf("Memilih {$bosses[$b_idx]['name']}");
            }
        } elseif ($mode === 4) {
            $this->bot_mode = 'tp_training';
            $this->tp_mission_index = 0;
            // Static list of TP missions to complete
            $this->tp_mission_list = [
                ['id' => 'msn_102'],
                ['id' => 'msn_103'],
                ['id' => 'msn_104'],
                ['id' => 'msn_105'],
                ['id' => 'msn_106'],
                ['id' => 'msn_107']
            ];
            $this->mission_id = $this->tp_mission_list[0]['id'];
            inf("Memulai Mode Quest TP/SS Daily (dari {$this->mission_id})...");
        } elseif ($mode === 5) {
            $this->bot_mode = 'eudemon';
            inf("Memulai Mode Eudemon Garden...");
            $hData = $this->amf->call('ItemDAO.getCharacterHuntingList', [$this->sessionkey]);
            if (is_array($hData) && isset($hData['hunting_cost'])) {
                // Not actually used for eudemons individually since we map costs hardcoded
            }

            $invData = $this->amf->call('ItemDAO.getCharacterInventory', [$this->sessionkey]);
            $this->kari_badge = 0;
            if (is_array($invData) && isset($invData['inventory_list'])) {
                foreach ($invData['inventory_list'] as $item) {
                    if ($item['item_id'] == 'item509') {
                        $this->kari_badge++;
                    }
                }
            }
            ok("Jumlah Kari Badge : {$this->kari_badge}");

            $bosses = [
                1 => ['name' => 'Mammoth King (A)', 'id' => 'aabbbc27ead2'],
                2 => ['name' => 'Oceans Queen (S)', 'id' => 'UNKNOWN_2'],
                3 => ['name' => 'Ghost Soldier (S)', 'id' => 'UNKNOWN_3'],
                4 => ['name' => 'Battle Angel (S)', 'id' => 'ceab9d156ca0'],
                5 => ['name' => 'Infernal Chimera (S)', 'id' => '1f07956e2b80'],
                6 => ['name' => 'Custom Boss (Input Manual)', 'id' => 'custom'],
            ];

            echo "  ┌─────────────────────────────────────────┐\n";
            echo "  │         Pilih Boss Eudemon Garden       │\n";
            echo "  ├─────────────────────────────────────────┤\n";
            foreach ($bosses as $i => $b) {
                echo "  │ [$i] " . str_pad($b['name'], 35) . " │\n";
            }
            echo "  └─────────────────────────────────────────┘\n";
            echo "  Pilih ID [1/2/3/4/5/6]: ";
            $boss_input = trim(fgets(STDIN));
            $b_idx = is_numeric($boss_input) ? (int) $boss_input : 1;
            if (!isset($bosses[$b_idx]))
                $b_idx = 1;

            $this->hunting_cost = 0; // Cost is 0 for Kari badge check
            if ($bosses[$b_idx]['id'] === 'custom') {
                echo "  Masukkan ID Room Boss (contoh: b62264120c64, 12 karakter) : ";
                $this->hunting_boss_id = trim(fgets(STDIN));
            } else {
                $this->hunting_boss_id = $bosses[$b_idx]['id'];
            }

            if (strpos($this->hunting_boss_id, 'UNKNOWN') !== false) {
                err("Boss ini ID-nya belum di-mapping dari Network Tab! Silakan pilih Mammoth King atau Infernal Chimera dulu, atau kasih ID ke saya.");
                return;
            }
            $this->hunting_msn_bg = $bosses[$b_idx]['name'];
            inf("Memilih {$bosses[$b_idx]['name']} (Kari Badge tidak dipakai / Jatah Harian diproses Server)");

        } elseif ($mode === 6) {
            echo "  Berapa kali putaran (loop) Misi SS ini? (contoh: 5, default: 1): ";
            $input_ss_loop = trim(fgets(STDIN));
            $this->ss_max_loop = is_numeric($input_ss_loop) && $input_ss_loop > 0 ? (int) $input_ss_loop : 1;
            $this->ss_current_loop = 1;

            $this->bot_mode = 'ss_training';
            $this->ss_mission_index = 0;
            $this->ss_mission_list = [
                ['id' => 'msn283'],
                ['id' => 'msn279'],
                ['id' => 'msn282'],
                ['id' => 'msn280'],
                ['id' => 'msn281']
            ];
            $this->mission_id = $this->ss_mission_list[0]['id'];
            inf("Memulai Mode Quest SS Daily (Putaran {$this->ss_current_loop}/{$this->ss_max_loop} dari {$this->mission_id})...");
        } elseif ($mode === 7) {
            echo "  Berapa putaran mau jalanin TP Daily ini? (contoh: 5) : ";
            $input_loop = trim(fgets(STDIN));
            $this->tp_max_loop = is_numeric($input_loop) && $input_loop > 0 ? (int) $input_loop : 1;

            $this->bot_mode = 'tp_training';
            $this->tp_mission_index = 0;
            $this->tp_mission_list = [
                ['id' => 'msn174'],
                ['id' => 'msn170'],
                ['id' => 'msn172'],
                ['id' => 'msn173'],
                ['id' => 'msn171']
            ];
            $this->mission_id = $this->tp_mission_list[0]['id'];
            inf("Memulai Mode Skip Quest TP {$this->tp_max_loop} Putaran (dari {$this->mission_id})...");
        } elseif ($mode === 8) {
            echo "  Masukkan ID Misi (contoh: msn174) : ";
            $input_msn = trim(fgets(STDIN));
            if (empty($input_msn)) {
                $input_msn = 'msn174'; // fallback
            }
            $this->bot_mode = 'tp_training';
            $this->tp_mission_index = 0;
            $this->tp_mission_list = [
                ['id' => $input_msn]
            ];
            $this->mission_id = $this->tp_mission_list[0]['id'];
            inf("Memulai Mode Custom Skip Quest (dari {$this->mission_id})...");
        } elseif ($mode === 9) {
            echo "  Masukkan ID Item yang mau dijual (contoh: 123, wpn123, item9) : ";
            $input_item = trim(fgets(STDIN));
            if (empty($input_item)) {
                err("ID Item tidak boleh kosong!");
                return;
            }
            $input_item = $this->normalizeItemId($input_item);

            // Otomatis set qty=1 dan loop=0 (sampai habis)
            $qty = 1;
            $loop_count = 0;

            $this->bot_mode = 'sell_item';
            $this->sell_item_id = $input_item;
            $this->sell_amount = $qty;
            $this->sell_loop = $loop_count;
            inf("Memulai Mode Auto Sell Item ($this->sell_item_id setiap $this->sell_amount, sampai tidak punya lagi)...");
        } elseif ($mode === 11) {
            echo "  Masukkan Skill ID (contoh: skill62, skill_62, atau 62): ";
            $input_skill = trim(fgets(STDIN));
            if (empty($input_skill)) {
                err("Skill ID tidak boleh kosong!");
                return;
            }
            $input_skill = strtolower($input_skill);
            $input_skill = str_replace(['_', '-'], '', $input_skill);

            if (preg_match('/^\d+$/', $input_skill)) {
                $input_skill = 'skill' . ltrim($input_skill, '0');
            }
            if (!preg_match('/^skill\d+$/', $input_skill)) {
                err("Skill ID tidak valid. Contoh format: skill62 atau 62.");
                return;
            }

            echo "  Pilih mata pembayaran: [1] Gold (default), [2] Token/Crystal: ";
            $input_curr = trim(fgets(STDIN));
            $currency = ($input_curr === '2' || strtolower($input_curr) === 'token') ? 1 : 0;

            $this->bot_mode = 'learn_single_skill';
            $this->learn_single_skill_id = $input_skill;
            $this->learn_single_skill_currency = $currency;
            inf("Memulai Mode Buy/Learn Skill: {$this->learn_single_skill_id} via " . ($currency === 1 ? 'Token' : 'Gold') . "...");
        } elseif ($mode === 10) {
            echo "  Masukkan ID Event Boss (contoh: ene_525) : ";
            $input_boss = trim(fgets(STDIN));
            if (empty($input_boss)) {
                $input_boss = 'ene_525';
            }
            echo "  Masukkan limit run / energi event (contoh: 50, atau 999 untuk tanpa target) : ";
            $input_energy = trim(fgets(STDIN));
            $this->bot_mode = 'event';
            $this->event_boss_id = $input_boss;
            $this->event_energy = is_numeric($input_energy) ? (int) $input_energy : 999;
            inf("Memulai Mode Event Boss ({$this->event_boss_id}) dilimit {$this->event_energy} run...");
        } elseif ($mode === 12) {
            $this->bot_mode = 'claim_gift';
            inf("Mengklaim hadiah One-Time Gift dari Event...");
        } else {
            $this->bot_mode = 'farming';
        }

        [$loop, $ok, $fail, $t0, $total_xp] = [0, 0, 0, time(), 0];

        while (!MAX_LOOPS || $loop < MAX_LOOPS) {
            if ($this->interrupted) {
                $this->printInterruptStatus('Main loop');
                break;
            }
            $loop++;
            $dur = time() - $t0;
            $rate = $dur ? round($ok / $dur * 3600) : 0;

            // Jalankan misi biasa (farming atau hunting)
            if ($this->bot_mode === 'sell_item') {
                $sell_status = $this->sellItem($this->sell_item_id, $this->sell_amount);

                if ($sell_status === 0) {
                    ok("Auto Sell Item berhenti karena item tidak dimiliki lagi.");
                    break;
                }
                if ($sell_status === 2) {
                    inf("Rate limited — tunggu 10 detik dan lanjutkan.");
                    sleep(10);
                    continue;
                }
                if ($sell_status === -1) {
                    wrn("Auto Sell Item berhenti karena error tidak terduga.");
                    break;
                }

                if ($this->sell_loop > 0 && $loop >= $this->sell_loop) {
                    ok("Auto Sell Item selesai (loop {$this->sell_loop}).");
                    break;
                }

                if ($this->sell_loop > 0) {
                    inf("Auto Sell lagi: loop {$loop}/{$this->sell_loop}.");
                } else {
                    inf("Auto Sell lagi: loop {$loop}/\u221E (sampai habis)");
                }

                // Setiap 10 loop, beri jeda ekstra 5 detik
                if ($loop % 10 === 0) {
                    inf("Cooldown ekstra tiap 10 loop: tidur 8 detik...");
                    sleep(8);
                }

                sleep(2);
                continue;
            }

            if ($this->bot_mode === 'use_item') {
                if (empty($this->use_item_list)) {
                    err("Use Item list kosong. Batal.");
                    break;
                }

                foreach ($this->use_item_list as $item) {
                    while (true) {
                        if ($this->interrupted) {
                            wrn("Interrupted saat mode use_item.");
                            break 3;
                        }

                        inf("Mencoba pakai item: {$item}...");
                        $status = $this->useItem($item);

                        if ($status === 1) {
                            sleep(2);
                            continue; // continue using item
                        }

                        if ($status === 2) {
                            inf("Rate limited. Tunggu 10 detik sebelum retry...");
                            sleep(10);
                            continue; // retry same item
                        }

                        if ($status === 0) {
                            inf("Item {$item} telah habis / tidak dimiliki lagi.");
                            break; // next item
                        }

                        if ($status === -1) {
                            err("Item {$item} gagal dipakai karena invalid_hash setelah semua kandidat hash.");
                            break;
                        }

                        err("Item {$item} gagal dipakai (unknown error). Berhenti.");
                        break;
                    }
                }

                ok("Mode Use Item selesai.");
                break;
            }

            if ($this->bot_mode === 'learn_skill') {
                $parts = explode('|', $this->sell_item_id);
                $el = $parts[0] ?? 'wind';
                $bp = isset($parts[1]) && $parts[1] === '1';
                $this->autoLearnSkillSet($el, $bp);
                break;
            }

            if ($this->bot_mode === 'buy_item') {
                $this->autoBuyItem($this->sell_item_id, $this->sell_amount);
                break;
            }

            if ($this->bot_mode === 'learn_single_skill') {
                $this->learnSingleSkill($this->learn_single_skill_id, $this->learn_single_skill_currency);
                break;
            }

            if ($this->bot_mode === 'unbanned') {
                $this->unbanned();
                break;
            }

            if ($this->bot_mode === 'scratch_free') {
                $this->autoScratch($this->scratch_times, $this->scratch_card_type, (float)$this->scratch_panel_id);
                break;
            }

            if ($this->bot_mode === 'claim_gift') {
                $res = $this->amf->call('EventService.claimOnceGift', [$this->sessionkey]);
                if (is_array($res) && isset($res['status']) && $res['status'] == 1) {
                    $reward = print_r($res, true);
                    ok("Klaim hadiah berhasil! Response: " . substr($reward, 0, 200) . "...");
                } else {
                    $err = isset($res['error']) ? $res['error'] : 'Sudah diklaim / Error';
                    err("Klaim gagal. Pesan server: $err");
                }
                break; // Cukup 1 kali eksekusi karena ini "Once Gift"
            }

            // Cek apakah butuh ujian otomatis (kalau auto_exam aktif)
            if ($this->auto_exam && in_array($this->char_lvl, [20, 40, 60, 80])) {
                if ($this->doExam()) {
                    $ok++;
                } else {
                    $fail++;
                    if ($fail > 3) {
                        wrn("Gagal ujian berturut-turut, re-login...");
                        $fail = 0;
                        $this->checkVersion();
                        if (!$this->login(NS_USERNAME, NS_PASSWORD))
                            break;
                        $this->loadChar();
                    }
                }
                continue; // Jangan lanjut ke startMission misi biasa
            }



            if ($this->is_hunting && $this->kari_badge < $this->hunting_cost) {
                inf("Kari Badge tidak cukup! Butuh {$this->hunting_cost}, sisa {$this->kari_badge}. Menghentikan Hunting House.");
                break;
            }
            $res = $this->startMission();
            if (is_array($res) && isset($res['tp_skipped'])) {
                sleep(rand(3, 7));
                continue;
            }
            if (is_array($res) && isset($res['fatal_error'])) {
                if ($res['fatal_error'] === 'no_times_left') {
                    inf("Eudemon Garden attempts exhausted. Menghentikan bot.");
                    break;
                }
            }
            if ($res === false) {
                $fail++;
                if ($fail % 5 === 0) {
                    wrn("Terlalu banyak gagal, re-login...");
                    $this->checkVersion();
                    $this->login(NS_USERNAME, NS_PASSWORD);
                }
                sleep(DELAY_SECS);
                continue;
            }

            // Jeda simulasi battle (khusus Farming: 5-10 detik, lainnya: 3-7 detik)
            if ($this->bot_mode === 'farming') {
                $battle_delay = rand(5, 20);
            } else if (in_array($this->bot_mode, ['tp_training', 'event'])) {
                $battle_delay = rand(3, 7);
            } else {
                $battle_delay = 1;
            }
            sleep($battle_delay);

            $xp_gained = $this->finishMission($res);
            if ($xp_gained !== false) {
                $ok++;
                $total_xp += $xp_gained;
                $xp_str = $xp_gained > 0 ? "+{$xp_gained} XP" : "XP ?";
                echo ts() . "\033[32m\u{2714}\033[0m " .
                    "#$loop │ Lv.\033[33m{$this->char_lvl}\033[0m │ " .
                    "\033[32m$xp_str\033[0m (Total: \033[36m{$total_xp}\033[0m) │ " .
                    "\033[32m\u{2714}$ok\033[0m \033[31m\u{2718}$fail\033[0m │ $rate msn/h\n";
                if ($this->bot_mode === 'event') {
                    $this->event_energy--;
                    inf("Sisa Energi Event: {$this->event_energy}");
                    if ($this->event_energy <= 0) {
                        ok("Energi event telah habis. Berhenti agar token tidak tersedot otomatis.");
                        break;
                    }
                }

                // Advance TP/SS mission index on success
                if ($this->bot_mode === 'tp_training') {
                    $this->tp_mission_index++;
                    if ($this->tp_mission_index >= count($this->tp_mission_list)) {
                        if ($this->tp_current_loop < $this->tp_max_loop) {
                            $this->tp_current_loop++;
                            $this->tp_mission_index = 0;
                            $this->mission_id = $this->tp_mission_list[$this->tp_mission_index]['id'];
                            inf("Putaran " . ($this->tp_current_loop - 1) . " selesai! Lanjut putaran ke-{$this->tp_current_loop} (dari {$this->mission_id})...");
                        } else {
                            ok("Semua misi TP Daily ({$this->tp_max_loop} putaran) sudah selesai tereksekusi!");
                            break;
                        }
                    } else {
                        $this->mission_id = $this->tp_mission_list[$this->tp_mission_index]['id'];
                        inf("Lanjut ke misi: {$this->mission_id}...");
                    }
                } else if ($this->bot_mode === 'ss_training') {
                    $this->ss_mission_index++;
                    if ($this->ss_mission_index >= count($this->ss_mission_list)) {
                        if ($this->ss_current_loop < $this->ss_max_loop) {
                            $this->ss_current_loop++;
                            $this->ss_mission_index = 0;
                            $this->mission_id = $this->ss_mission_list[$this->ss_mission_index]['id'];
                            inf("Putaran " . ($this->ss_current_loop - 1) . " selesai! Lanjut putaran ke-{$this->ss_current_loop} (dari {$this->mission_id})...");
                        } else {
                            ok("Semua misi SS Daily ({$this->ss_max_loop} putaran) sudah selesai tereksekusi!");
                            break;
                        }
                    } else {
                        $this->mission_id = $this->ss_mission_list[$this->ss_mission_index]['id'];
                        inf("Lanjut ke misi: {$this->mission_id}...");
                    }
                }
            } else {
                $fail++;
            }
            if ($this->bot_mode === 'farming') {
                $extra_sleep = rand(4, 15);
            } else if ($this->bot_mode === 'tp_training') {
                $extra_sleep = rand(3, 7);
            } else {
                $extra_sleep = 0;
            }
            sleep(DELAY_SECS + $extra_sleep);
        }

        echo "\n  " . str_repeat("─", 50) . "\n";
        ok("Selesai! Total XP: $total_xp | \u{2714}$ok berhasil, \u{2718}$fail gagal.");
    }


}

// ============================================================
//  RUN
// ============================================================
if (basename(__FILE__) === basename($_SERVER['PHP_SELF'])) {
    $bot = new Bot();
    $bot->checkVersion();
    if ($bot->login(NS_USERNAME, NS_PASSWORD)) {
        if ($bot->loadChar()) {
            $bot->run();
        }
    }
}
