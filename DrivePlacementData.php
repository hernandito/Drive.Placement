<?php
/*
 * Drive Placement - shared data layer.
 *
 * Builds the three things both the full Utilities page and the Dashboard tile
 * need, so the two can never drift:
 *   $driveData   - every drive (array, pool, parity, flash, UD) with temp,
 *                  usage, health, filesystem and category.
 *   $savedLayout - parsed layout.json (columns, metadata, categoryColors, settings).
 *   $dpDark      - true when unRAID is on a dark skin.
 *
 * require_once this file; it is safe to include from both pages.
 *
 * Optional caching: define DP_DATA_CACHE_TTL (seconds) BEFORE including to serve
 * $driveData from a short-lived cache. The Dashboard tile sets this so frequent
 * dashboard refreshes don't re-run smartctl/lsblk on every poll; the full
 * interactive page leaves it unset and always reads fresh.
 */

if (!function_exists('dp_formatSize')) {

    function dp_formatSize($bytes) {
        if (!is_numeric($bytes) || $bytes <= 0) return 'Unknown';
        $tb = $bytes / 1000000000000;
        if ($tb >= 0.9) return round($tb) . ' TB';
        return round($bytes / 1000000000) . ' GB';
    }

    // Like dp_formatSize but keeps 2 decimals for TB (used for the "Free:" label).
    function dp_formatSizePrecise($bytes) {
        if (!is_numeric($bytes) || $bytes <= 0) return '';
        $tb = $bytes / 1000000000000;
        if ($tb >= 1) return round($tb, 2) . ' TB';
        return round($bytes / 1000000000) . ' GB';
    }

    // Read a drive temperature for Unassigned Devices (unRAID doesn't put UD temps in disks.ini).
    // Standby-safe: `-n standby` returns WITHOUT spinning up a sleeping disk, so idle drives stay asleep.
    function dp_udProbeTemp($devName) {
        if (!preg_match('/^[a-z0-9]+$/', $devName)) return ['temp' => null, 'spundown' => false];
        $out = (string) shell_exec('timeout 5 smartctl -A -n standby /dev/' . $devName . ' 2>&1');
        if ($out === '') return ['temp' => null, 'spundown' => false];
        if (stripos($out, 'STANDBY') !== false || stripos($out, 'SLEEP') !== false)
            return ['temp' => null, 'spundown' => true];
        if (preg_match('/Temperature:\s+(\d+)\s*Cel/i', $out, $m)) return ['temp' => (int)$m[1], 'spundown' => false];
        if (preg_match('/Current Drive Temperature:\s+(\d+)/i', $out, $m)) return ['temp' => (int)$m[1], 'spundown' => false];
        foreach (explode("\n", $out) as $ln) {
            if (preg_match('/(Temperature_Celsius|Airflow_Temperature|Temperature_Internal)/i', $ln)) {
                if (preg_match('/-\s+(\d+)(?:\s+\([^)]*\))?\s*$/', trim($ln), $mm)) return ['temp' => (int)$mm[1], 'spundown' => false];
            }
        }
        return ['temp' => null, 'spundown' => false];
    }

    // Model Family from smartmontools' own drive database (drivedb.h), looked up by model string with
    // `smartctl -P showall MODEL`: this reads only the database, never a disk, so a sleeping disk stays asleep.
    // Cached per model in RAM (/var/local); the cache is dropped when smartctl or its drivedb changes.
    // A lookup that did not answer (no smartctl, timeout) is not cached.
    function dp_family($model) {
        static $cache = null, $dirty = false;
        $file = '/var/local/driveplacement-family.json';
        $model = trim((string)$model);
        if ($model === '' || strlen($model) > 64 || !preg_match('/^[\x20-\x7e]+$/', $model)) return '';
        if ($cache === null) {
            $stamp = '';
            foreach (['/usr/sbin/smartctl', '/usr/share/smartmontools/drivedb.h', '/var/lib/smartmontools/drivedb/drivedb.h'] as $f)
                $stamp .= is_file($f) ? $f . ':' . filemtime($f) . ';' : '';
            $c = json_decode((string)@file_get_contents($file), true);
            $cache = (is_array($c) && ($c['stamp'] ?? '') === $stamp && is_array($c['m'] ?? null)) ? $c : ['stamp' => $stamp, 'm' => []];
            register_shutdown_function(function () use (&$cache, &$dirty, $file) {
                $tmp = "$file." . getmypid();
                if ($dirty && @file_put_contents($tmp, json_encode($cache)) !== false) @rename($tmp, $file);
            });
        }
        if (!array_key_exists($model, $cache['m'])) {
            $out = (string)shell_exec('timeout 5 smartctl -P showall ' . escapeshellarg($model) . ' 2>&1');
            if (!preg_match('/smartmontools Database|No presets are defined/', $out)) return '';
            $cache['m'][$model] = preg_match('/^MODEL FAMILY:\s*(.+)$/m', $out, $m) ? trim($m[1]) : '';
            $dirty = true;
        }
        return $cache['m'][$model];
    }

    // Tidy a raw filesystem type into a short lowercase label. '' = don't show (parity / none).
    function dp_prettyFs($fs) {
        $fs = strtolower(trim((string)$fs));
        if ($fs === '' || $fs === 'auto' || $fs === '-') return '';
        $map = [
            'zfs_member' => 'zfs', 'zfs' => 'zfs', 'linux_raid_member' => 'raid',
            'vfat' => 'fat', 'fat16' => 'fat', 'fat32' => 'fat',
            'ntfs' => 'ntfs', 'exfat' => 'exfat', 'xfs' => 'xfs', 'btrfs' => 'btrfs',
            'ext4' => 'ext4', 'ext3' => 'ext3', 'ext2' => 'ext2', 'iso9660' => 'iso', 'swap' => 'swap',
        ];
        return $map[$fs] ?? $fs;
    }

    // Map a drive's unRAID "type" to a Drive Placement category key.
    // Mirrors renderCardContent() in DrivePlacement.js exactly.
    function dp_category($type) {
        $t = strtolower((string)$type);
        $cat = 'array';
        if (strpos($t, 'parity') !== false) $cat = 'parity';
        if (strpos($t, 'cache')  !== false) $cat = 'pool';
        if (strpos($t, 'flash')  !== false) $cat = 'flash';
        else if (strpos($t, 'unassigned') !== false) $cat = 'unassigned';
        return $cat;
    }

    // Short category label for the card badge / chip.
    function dp_categoryLabel($cat) {
        $m = ['array' => 'Data', 'parity' => 'Parity', 'pool' => 'Pool', 'unassigned' => 'UD', 'flash' => 'Flash'];
        return $m[$cat] ?? 'Data';
    }

    /* ---------------- SMART watch ----------------
     * Reads the SMART reports unRAID's monitor already keeps in /var/local/emhttp/smart/<name>
     * (no smartctl call, no disk is woken) and turns them into an alert level:
     *
     *   fail (red card)   - the drive itself is failing:
     *                       SMART self-test FAILED, an attribute FAILING_NOW,
     *                       a large stack (reallocated >= 100, pending or offline-uncorrectable >= 10),
     *                       or any INCREASE in reallocated (5), reported-uncorrectable (187),
     *                       pending (197) or offline-uncorrectable (198) sectors.
     *   warn (amber card) - probably a cable / connection problem, not the drive:
     *                       an INCREASE in UDMA CRC errors (199) or command timeouts (188).
     *
     * "Increase" is against the counts stored per drive (by serial) in smart-watch.json on the
     * flash. The first time a drive is seen its current counts are stored and nothing alerts, so
     * old, settled counts never raise an alarm. Counts that drop are lowered in the file. An
     * increase keeps alerting until "Accept current counts" (Edit panel, smart-accept.php).
     * The file is written only when something changes.
     */
    function dp_smartLabels() {
        return [5 => 'Reallocated sectors', 187 => 'Reported uncorrectable errors', 197 => 'Pending sectors',
                198 => 'Offline uncorrectable sectors', 199 => 'UDMA CRC errors', 188 => 'Command timeouts'];
    }

    // Parse one cached SMART report: overall result, FAILING_NOW attributes, raw counts of the watched ones.
    function dp_smartRead($name) {
        $r = ['ok' => false, 'failed' => false, 'failing' => [], 'counts' => []];
        if (!preg_match('/^[\w.~-]+$/', (string)$name)) return $r;
        $file = "/var/local/emhttp/smart/$name";
        if (!is_file($file) || filesize($file) === 0) return $r;
        $text = (string)@file_get_contents($file);
        $r['ok'] = true;
        // Same test as unRAID's Dashboard: grep -Pom1 '^SMART.+: \K[A-Z]+' (e.g. "...result: FAILED!")
        if (preg_match('/^SMART.+: ([A-Z]+)/m', $text, $m) && in_array($m[1], ['FAILED', 'NOK'], true)) $r['failed'] = true;
        $labels = dp_smartLabels();
        foreach (explode("\n", $text) as $ln) {
            $f = preg_split('/\s+/', trim($ln));
            if (count($f) < 10 || !ctype_digit($f[0])) continue;
            $id = (int)$f[0];
            if (strpos($f[8], 'FAILING_NOW') !== false)
                $r['failing'][] = $labels[$id] ?? ucfirst(strtolower(str_replace('_', ' ', $f[1])));
            if (isset($labels[$id]) && preg_match('/^\d+/', $f[9], $mm)) $r['counts'][$id] = (int)$mm[0];
        }
        return $r;
    }

    function dp_smartWatchFile() { return '/boot/config/plugins/driveplacement/smart-watch.json'; }
    function dp_smartWatchLoad() {
        $w = json_decode((string)@file_get_contents(dp_smartWatchFile()), true);
        return is_array($w) ? $w : [];
    }
    function dp_smartWatchSave($w) {
        $f = dp_smartWatchFile();
        @mkdir(dirname($f), 0755, true);
        if (@file_put_contents("$f.tmp", json_encode($w, JSON_PRETTY_PRINT), LOCK_EX) !== false) @rename("$f.tmp", $f);
    }

    // Assess one drive. $name = unRAID name (disk3, parity, cache) or sdX for UD; $serial = watch key.
    // Returns ['level' => ok|warn|fail, 'reasons' => [...], 'growth' => bool (Accept can clear it)].
    function dp_smartAssess($name, $serial, &$watch, &$dirty) {
        $out = ['level' => 'ok', 'reasons' => [], 'growth' => false];
        $s = dp_smartRead($name);
        if (!$s['ok'] || $serial === '') return $out;
        $labels = dp_smartLabels();
        $cur  = $s['counts'];

        // First sight: remember the current counts, alert on nothing that already existed.
        if (!isset($watch[$serial]['base']) || !is_array($watch[$serial]['base'])) {
            $watch[$serial] = ['base' => $cur, 'since' => date('Y-m-d')];
            $dirty = true;
        }
        $base  = $watch[$serial]['base'];
        $since = $watch[$serial]['since'] ?? '';
        foreach ($cur as $id => $v) {                      // a count that dropped (e.g. pending re-mapped) lowers the base
            if (isset($base[$id]) && $v < $base[$id]) { $base[$id] = $v; $watch[$serial]['base'][$id] = $v; $dirty = true; }
            if (!isset($base[$id])) { $base[$id] = $v; $watch[$serial]['base'][$id] = $v; $dirty = true; }
        }

        $fail = []; $warn = [];
        if ($s['failed']) $fail[] = 'SMART self-test: FAILED. The drive reports that it is failing. Back up its data and replace it.';
        foreach (array_unique($s['failing']) as $lab) $fail[] = "$lab: failing now (past the manufacturer's limit). Replace this drive.";
        if (($cur[5] ?? 0) >= 100) $fail[] = 'Reallocated sectors: ' . $cur[5] . '. A large number of bad sectors. Plan to replace this drive.';
        foreach ([197, 198] as $id) if (($cur[$id] ?? 0) >= 10) $fail[] = $labels[$id] . ': ' . $cur[$id] . '. Data on the drive cannot be read reliably. Replace this drive.';
        $from = $since !== '' ? " since $since" : '';
        foreach ([5, 187, 197, 198] as $id) {
            if (isset($cur[$id], $base[$id]) && $cur[$id] > $base[$id]) {
                $fail[] = $labels[$id] . ': ' . $base[$id] . ' → ' . $cur[$id] . "$from. The drive is developing new bad sectors. Back up its data and plan to replace it.";
                $out['growth'] = true;
            }
        }
        foreach ([199 => 'Data errors between the drive and its controller. Usually a loose or faulty SATA cable or backplane connection, not the drive itself. Reseat or replace the cable.',
                  188 => 'The drive did not answer in time. Often a cable, controller or power problem rather than the drive itself. Check its cable and power connection.'] as $id => $why) {
            if (isset($cur[$id], $base[$id]) && $cur[$id] > $base[$id]) {
                $warn[] = $labels[$id] . ': ' . $base[$id] . ' → ' . $cur[$id] . "$from. $why";
                $out['growth'] = true;
            }
        }
        if ($fail)      { $out['level'] = 'fail'; $out['reasons'] = array_merge($fail, $warn); }
        elseif ($warn)  { $out['level'] = 'warn'; $out['reasons'] = $warn; }
        return $out;
    }

    // SMR (drive-managed shingled recording): two signals only, each with its source. 1) the smartmontools drive
    // database names the model's family "(SMR)" (dp_family); 2) the model number is on smr-models.json, where every
    // entry names the vendor document or community list it comes from. Never guessed from capacity or price.
    function dp_smr($model, $family) {
        static $list = null;
        if ($list === null) {
            $list = json_decode((string)@file_get_contents(__DIR__ . '/smr-models.json'), true);
            if (!is_array($list)) $list = ['models' => [], 'strip_prefixes' => [], 'family_marker' => 'SMR)'];
        }
        $info = null;
        if ($family !== '' && strpos($family, $list['family_marker']) !== false)
            $info = ['signals' => ['family'], 'family' => $family];
        $key = strtoupper(trim((string)$model));
        foreach ($list['strip_prefixes'] as $p) if (strpos($key, $p) === 0) $key = substr($key, strlen($p));
        foreach ($list['models'] as $e) {
            $n = strlen($e['model']);
            if (strncmp($key, $e['model'], $n) !== 0) continue;
            if (strlen($key) === $n || strpos('-_ ', $key[$n]) !== false) {
                $info = $info ?? ['signals' => []];
                $info['signals'][] = 'list';
                $info += ['model' => $e['model'], 'product' => $e['product'], 'tier' => $e['tier'], 'source' => $e['source'], 'url' => $e['url']];
                break;
            }
        }
        return $info;
    }

    // Build the full $driveData list from disks.ini + lsblk (UD) probing.
    function dp_buildDriveData() {
        $smartWatch = dp_smartWatchLoad();
        $smartDirty = false;
        $disks = parse_ini_file("/var/local/emhttp/disks.ini", true);
        $driveData = [];
        $assignedDevices = [];
        $cardById = [];   // disk id => index in $driveData: one card per physical drive
        if (!is_array($disks)) $disks = [];

        foreach ($disks as $diskName => $data) {
            if (empty($data['id']) || ($data['status'] ?? '') === 'DISK_NP') continue;
            if (!empty($data['device'])) $assignedDevices[] = $data['device'];

            // Internal boot (Unraid 7.3+) with a data partition lists the same drive twice in disks.ini:
            // once as the boot pool ("flash", type Boot) and once as the pool on the rest of the drive
            // ("fast", type Cache), with the same id. Show the drive once, as the pool that holds the data.
            $seen = $cardById[$data['id']] ?? null;
            if ($seen !== null && !(($driveData[$seen]['type'] ?? '') === 'Boot' && ($data['type'] ?? '') !== 'Boot')) continue;

            // USB devices carry a "-0:0" (host:LUN) suffix after the serial; it isn't part of it.
            $idParts = explode('_', preg_replace('/-\d+:\d+$/', '', $data['id']));
            if (count($idParts) > 1) {
                $cleanSerial = array_pop($idParts);
                $cleanModel  = implode(' ', $idParts);
            } else {
                $cleanSerial = $data['id'];
                $cleanModel  = !empty($data['model']) ? $data['model'] : 'Unknown';
            }

            $status    = $data['status'] ?? '';
            $numErrors = (int)($data['numErrors'] ?? 0);
            $udColor   = $data['color'] ?? '';
            $health    = 'ok';
            if (($status !== 'DISK_OK' && $status !== '') || $numErrors > 0 || strpos($udColor, 'red') === 0) $health = 'issue';
            $alerts = [];
            if ($health === 'issue') $alerts[] = $numErrors > 0
                ? "unRAID reports $numErrors read/write error" . ($numErrors > 1 ? 's' : '') . ' on this drive since the array started.'
                : 'unRAID reports this drive as disabled or not working.';
            $smart = ['level' => 'ok', 'reasons' => [], 'growth' => false];
            if (($data['type'] ?? '') !== 'Flash') $smart = dp_smartAssess($data['name'] ?? '', $cleanSerial, $smartWatch, $smartDirty);
            if ($smart['level'] === 'fail') $health = 'issue';
            elseif ($smart['level'] === 'warn' && $health === 'ok') $health = 'warning';
            $alerts = array_merge($alerts, $smart['reasons']);

            $tempRaw  = $data['temp'] ?? '';
            $temp     = is_numeric($tempRaw) ? (int)$tempRaw : null;
            $spundown = (($data['spundown'] ?? '0') === '1');

            $fsSize    = (float)($data['fsSize'] ?? 0);
            $fsUsed    = (float)($data['fsUsed'] ?? 0);
            $usedPct   = $fsSize > 0 ? (int)round($fsUsed / $fsSize * 100) : null;
            $freeLabel = $fsSize > 0 ? dp_formatSizePrecise(((float)($data['fsFree'] ?? 0)) * 1024) : null;

            $card = [
                'id' => $data['id'],
                'name' => $data['name'],
                'smr' => dp_smr($cleanModel, dp_family($cleanModel)),
                'model' => $cleanModel,
                'serial' => $cleanSerial,
                'size' => dp_formatSize(($data['size'] ?? 0) * 1024),
                'type' => $data['type'] ?? 'Data',
                'mediaType' => 'default',
                'temp' => $temp,
                'spundown' => $spundown,
                'health' => $health,
                'alerts' => $alerts,
                'smartName' => $data['name'] ?? '',
                'smartKey' => $cleanSerial,
                'canAccept' => $smart['growth'],
                'usedPct' => $usedPct,
                'freeLabel' => $freeLabel,
                'format' => dp_prettyFs($data['fsType'] ?? ''),
                'mounted' => true,
                'partitions' => []
            ];
            if ($seen !== null) { $driveData[$seen] = $card; continue; }
            $cardById[$data['id']] = count($driveData);
            $driveData[] = $card;
        }

        $lsblk_output = shell_exec('lsblk -n -P -b -o NAME,PKNAME,TYPE,MODEL,SERIAL,WWN,SIZE,ROTA,FSTYPE,LABEL,MOUNTPOINT,FSSIZE,FSUSED,FSAVAIL 2>/dev/null');
        $allRows = [];
        foreach (explode("\n", trim((string)$lsblk_output)) as $line) {
            if ($line === '') continue;
            preg_match_all('/([A-Z%]+)="([^"]*)"/', $line, $matches);
            $row = [];
            foreach ($matches[1] as $index => $key) $row[$key] = trim($matches[2][$index]);
            $allRows[] = $row;
        }
        $partsByDisk = [];
        foreach ($allRows as $row) {
            if (($row['TYPE'] ?? '') === 'part' && !empty($row['PKNAME'])) $partsByDisk[$row['PKNAME']][] = $row;
        }

        foreach ($allRows as $row) {
            if (($row['TYPE'] ?? '') !== 'disk') continue;
            $devName = $row['NAME'] ?? '';
            if ($devName === '' || strpos($devName, 'loop') === 0 || strpos($devName, 'ram') === 0 || strpos($devName, 'md') === 0 || strpos($devName, 'zram') === 0 || in_array($devName, $assignedDevices)) continue;

            $serial = !empty($row['SERIAL']) ? $row['SERIAL'] : $devName;
            $probe  = dp_udProbeTemp($devName);

            $parts = $partsByDisk[$devName] ?? [];
            if (empty($parts) && ((($row['FSTYPE'] ?? '') !== '') || (($row['MOUNTPOINT'] ?? '') !== ''))) $parts = [$row];

            $partList = [];
            foreach ($parts as $p) {
                $pSize = (float)($p['FSSIZE'] ?? 0);
                $pName = $p['LABEL'] ?? '';
                if ($pName === '') { $mp = $p['MOUNTPOINT'] ?? ''; $pName = $mp !== '' ? basename($mp) : ($p['NAME'] ?? ''); }
                $partList[] = [
                    'name'      => $pName,
                    'format'    => dp_prettyFs($p['FSTYPE'] ?? ''),
                    'mounted'   => (($p['MOUNTPOINT'] ?? '') !== ''),
                    'usedPct'   => $pSize > 0 ? (int)round(((float)($p['FSUSED'] ?? 0)) / $pSize * 100) : null,
                    'freeLabel' => $pSize > 0 ? dp_formatSizePrecise((float)($p['FSAVAIL'] ?? 0)) : null,
                    'size'      => dp_formatSize((float)($p['SIZE'] ?? 0)),
                ];
            }

            $multi = count($partList) > 1;
            $topFmt = ''; $topUsed = null; $topFree = null; $mounted = false;
            if (count($partList) === 1) {
                $p0 = $partList[0];
                $topFmt = $p0['format']; $topUsed = $p0['usedPct']; $topFree = $p0['freeLabel']; $mounted = $p0['mounted'];
            } elseif ($multi) {
                $mounted = true;
            }

            $stableId = !empty($row['SERIAL']) ? $row['SERIAL'] : (!empty($row['WWN']) ? $row['WWN'] : $devName);
            $udSmart  = dp_smartAssess($devName, (string)$stableId, $smartWatch, $smartDirty);   // unRAID keeps UD reports as smart/sdX

            $driveData[] = [
                'id' => "ud_" . md5($stableId),
                'name' => 'Mount: /dev/' . strtolower($devName),
                'smr' => dp_smr($row['MODEL'] ?? '', dp_family($row['MODEL'] ?? '')),
                'model' => !empty($row['MODEL']) ? $row['MODEL'] : 'Unknown',
                'serial' => $serial,
                'size' => dp_formatSize((float)($row['SIZE'] ?? 0)),
                'type' => 'Unassigned',
                'mediaType' => 'default',
                'temp' => $probe['temp'],
                'spundown' => $probe['spundown'],
                'health' => $udSmart['level'] === 'fail' ? 'issue' : ($udSmart['level'] === 'warn' ? 'warning' : 'ok'),
                'alerts' => $udSmart['reasons'],
                'smartName' => $devName,
                'smartKey' => (string)$stableId,
                'canAccept' => $udSmart['growth'],
                'usedPct' => $topUsed,
                'freeLabel' => $topFree,
                'format' => $topFmt,
                'mounted' => $mounted,
                'partitions' => $multi ? $partList : []
            ];
        }

        if ($smartDirty) dp_smartWatchSave($smartWatch);
        return $driveData;
    }
}

// smart-accept.php only needs the functions above.
if (defined('DP_NO_BUILD')) return;

// ---- Resolve $driveData (with optional short-lived cache) ----
$dpCacheTtl  = defined('DP_DATA_CACHE_TTL') ? (int)DP_DATA_CACHE_TTL : 0;
$dpCacheFile = '/tmp/driveplacement-data-cache.json';
$driveData   = null;
if ($dpCacheTtl > 0 && is_file($dpCacheFile) && (time() - (int)@filemtime($dpCacheFile) < $dpCacheTtl)) {
    $cached = json_decode((string)@file_get_contents($dpCacheFile), true);
    if (is_array($cached)) $driveData = $cached;
}
if ($driveData === null) {
    $driveData = dp_buildDriveData();
    if ($dpCacheTtl > 0) @file_put_contents($dpCacheFile, json_encode($driveData));
}


// ---- layout.json ----
$dpLayoutFile = "/boot/config/plugins/driveplacement/layout.json";
$savedLayout  = is_file($dpLayoutFile) ? json_decode((string)file_get_contents($dpLayoutFile), true) : null;

// ---- dark-skin detection ----
if (!isset($dpDark)) {
    $dpThemeName = '';
    if (isset($display['theme'])) {
        $dpThemeName = $display['theme'];
    } else {
        $dynCfg = @parse_ini_file("/boot/config/plugins/dynamix/dynamix.cfg", true);
        $dpThemeName = $dynCfg['display']['theme'] ?? 'white';
    }
    $dpDark = in_array(strtolower($dpThemeName), ['black', 'gray', 'grey']);
}
?>
