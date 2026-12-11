<?php
/**
 * Business logic: patients, loyalty rules, notifications, platform events.
 * Never reports a notification as sent unless Apple/Google actually accepted the request.
 */
final class Service
{
    /** @var Db */
    public $db;

    public function __construct(Db $db) { $this->db = $db; }

    /* ---------- program (stamps) ---------- */
    public function defaultProgram(): array
    {
        $d = (array)Config::get('program', []);
        return [
            'stampsPerVisit' => Util::clamp($d['stampsPerVisit'] ?? 1, 1, 5, 1),
            'rewardAt' => Util::clamp($d['rewardAt'] ?? 10, 2, 50, 10),
            'rewardText' => Util::cleanText((string)($d['rewardText'] ?? 'خصم على زيارتك القادمة'), 80) ?: 'خصم على زيارتك القادمة',
            'cooldownHours' => Util::clamp($d['cooldownHours'] ?? 12, 0, 168, 12),
            'completionRewardText' => Util::cleanText((string)($d['completionRewardText'] ?? 'جلسة تنظيف مجانية'), 80) ?: 'جلسة تنظيف مجانية',
        ];
    }
    public function program(): array
    {
        $saved = $this->db->getSetting('program');
        return is_array($saved) ? array_merge($this->defaultProgram(), $this->sanitizeProgram($saved)) : $this->defaultProgram();
    }
    public function sanitizeProgram(array $in, ?array $base = null): array
    {
        $d = $base ?? $this->defaultProgram();
        return [
            'stampsPerVisit' => Util::clamp($in['stampsPerVisit'] ?? $d['stampsPerVisit'], 1, 5, $d['stampsPerVisit']),
            'rewardAt' => Util::clamp($in['rewardAt'] ?? $d['rewardAt'], 2, 50, $d['rewardAt']),
            'rewardText' => Util::cleanText((string)($in['rewardText'] ?? ''), 80) ?: $d['rewardText'],
            'cooldownHours' => Util::clamp($in['cooldownHours'] ?? $d['cooldownHours'], 0, 168, $d['cooldownHours']),
            'completionRewardText' => Util::cleanText((string)($in['completionRewardText'] ?? ''), 80) ?: $d['completionRewardText'],
        ];
    }
    public function saveProgram(array $in): array
    {
        $p = $this->sanitizeProgram($in, $this->program());
        $this->db->setSetting('program', $p);
        // the pass shows the program: refresh every pass so the card matches
        foreach ($this->db->all("SELECT id FROM patients WHERE pass_status = 'active'") as $r) $this->touch($r['id'], false);
        return $p;
    }

    /* ---------- serialisation ---------- */
    public function installOpen(array $p): bool
    {
        return (int)$p['install_open'] === 1 && (int)$p['install_expires_at'] > Util::now();
    }
    public function installUrl(array $p): ?string
    {
        return $this->installOpen($p) ? Config::publicUrl() . '/w/' . $p['install_token'] : null;
    }
    public function toApi(array $p): array
    {
        $n = function ($v) { return $v === null ? null : (int)$v; };
        return [
            'id' => $p['id'], 'name' => $p['name'], 'phone' => $p['phone'],
            'token' => $p['card_code'], 'cardCode' => $p['card_code'],        // barcode value (check-in), NOT the install link
            'installUrl' => $this->installUrl($p),
            'createdAt' => (int)$p['created_at'], 'pass' => $p['pass_status'], 'platform' => $p['platform'],
            'addedAt' => $n($p['added_at']), 'removedAt' => $n($p['removed_at']),
            'visits' => (int)$p['visits'], 'lastVisitAt' => $n($p['last_visit_at']), 'lastNotifAt' => $n($p['last_notif_at']),
            'stamps' => (int)$p['stamps'], 'redeemed' => (int)$p['redeemed'], 'lastStampAt' => $n($p['last_stamp_at']),
            'nextApptAt' => $n($p['next_appt_at']),
            'completion' => in_array($p['completion_status'], ['none', 'ready', 'redeemed'], true) ? $p['completion_status'] : 'none',
            'treatmentDoneAt' => $n($p['treatment_done_at']), 'completionsRedeemed' => (int)$p['completions_redeemed'],
        ];
    }
    public function state(): array
    {
        $events = array_map(function ($e) {
            return ['id' => $e['id'], 'ts' => (int)$e['ts'], 'type' => $e['type'], 'patientId' => $e['patient_id'],
                'patientName' => $e['patient_name'], 'text' => $e['text'], 'sim' => false];
        }, $this->db->recentEvents(300));
        return [
            'settings' => [
                'clinicName' => (string)Config::get('clinic_name', 'العيادة'), 'baseUrl' => Config::publicUrl(),
                'program' => $this->program(),
                'platforms' => ['apple' => Config::appleEnabled(), 'google' => Config::googleEnabled()],
                'status' => Config::status(),
            ],
            'patients' => array_map([$this, 'toApi'], $this->db->patients()),
            'events' => $events,
        ];
    }

    /* ---------- patients ---------- */
    /** @return array{ok:bool,error?:string,patient?:array} */
    public function createPatient(string $name, string $phoneRaw): array
    {
        $name = Util::cleanText($name, 80);
        $phone = Util::normPhone($phoneRaw);
        if (mb_strlen($name, 'UTF-8') < 2) return ['ok' => false, 'error' => 'اكتب اسم المريض.'];
        if ($phone === '') return ['ok' => false, 'error' => 'رقم الموبايل لازم يكون أرقام فقط (8 إلى 15 رقم).'];
        $key = Util::phoneKey($phone);
        if ($this->db->patientBy('phone_key', $key)) return ['ok' => false, 'error' => 'الرقم ده مسجّل قبل كده.'];
        $now = Util::now();
        $id = Util::rand(9);
        $this->db->run('INSERT INTO patients (id, name, phone, phone_key, install_token, install_open, install_expires_at, card_code, serial, updated_at, created_at)
            VALUES (?,?,?,?,?,?,?,?,?,?,?)', [
            $id, $name, $phone, $key, Util::rand(18), 1, $now + $this->installTtlMs(), Util::rand(18), Util::rand(18), $now, $now,
        ]);
        $p = $this->db->patientBy('id', $id);
        $this->db->logEvent('patient_added', $p);
        return ['ok' => true, 'patient' => $p];
    }
    private function installTtlMs(): int { return Util::clamp(Config::get('install.ttl_days', 14), 1, 90, 14) * 86400000; }

    /** Staff re-issue: new install link (old one dies), card stays. */
    public function reissue(string $id): ?array
    {
        $p = $this->db->patientBy('id', $id);
        if (!$p) return null;
        $this->db->updatePatient($id, ['install_token' => Util::rand(18), 'install_open' => 1, 'install_hits' => 0, 'install_expires_at' => Util::now() + $this->installTtlMs()]);
        $this->db->logEvent('install_reissued', $p);
        return $this->db->patientBy('id', $id);
    }

    public function setAppointment(string $id, ?int $ts): ?array
    {
        $p = $this->db->patientBy('id', $id);
        if (!$p) return null;
        $this->db->updatePatient($id, ['next_appt_at' => $ts ?: null]);
        $this->touch($id, true);
        return $this->db->patientBy('id', $id);
    }

    /* ---------- loyalty ---------- */
    /** @return array{ok:bool,error?:string,stamped?:bool,patient?:array} */
    public function checkin(string $code): array
    {
        $p = $code === '' ? null : $this->db->patientBy('card_code', $code);
        if (!$p) return ['ok' => false, 'error' => 'الكود ده مش مسجّل.'];
        $pr = $this->program(); $now = Util::now();
        $cool = $pr['cooldownHours'] * 3600 * 1000;
        $stamped = $p['last_stamp_at'] === null || $now - (int)$p['last_stamp_at'] >= $cool;
        $f = ['visits' => (int)$p['visits'] + 1, 'last_visit_at' => $now];
        if ($stamped) { $f['stamps'] = (int)$p['stamps'] + $pr['stampsPerVisit']; $f['last_stamp_at'] = $now; }
        $this->db->updatePatient($p['id'], $f);
        $this->db->logEvent('visit', $p, $stamped ? '+' . $pr['stampsPerVisit'] . ' ختم' : 'بدون ختم (مختوم من أقل من ' . $pr['cooldownHours'] . ' ساعة)');
        $this->touch($p['id'], true);
        return ['ok' => true, 'stamped' => $stamped, 'patient' => $this->db->patientBy('id', $p['id'])];
    }

    public function redeem(string $id): array
    {
        $p = $this->db->patientBy('id', $id);
        if (!$p) return ['ok' => false, 'error' => 'المريض مش موجود.'];
        $pr = $this->program();
        if ((int)$p['stamps'] < $pr['rewardAt']) return ['ok' => false, 'error' => 'الأختام لسه ما كملتش.'];
        $this->db->updatePatient($id, ['stamps' => (int)$p['stamps'] - $pr['rewardAt'], 'redeemed' => (int)$p['redeemed'] + 1]);
        $this->db->logEvent('reward_redeemed', $p, $pr['rewardText']);
        $this->touch($id, false);
        return ['ok' => true, 'patient' => $this->db->patientBy('id', $id)];
    }

    /* ---------- treatment-completion reward (one-time, separate from stamps) ---------- */
    public function completeTreatment(string $id): array
    {
        $p = $this->db->patientBy('id', $id);
        if (!$p) return ['ok' => false, 'code' => 404, 'error' => 'المريض مش موجود.'];
        if ($p['completion_status'] === 'ready') return ['ok' => false, 'code' => 400, 'error' => 'هدية إنهاء العلاج اتسجّلت قبل كده ولسه ما اتصرفتش.'];
        $this->db->updatePatient($id, ['completion_status' => 'ready', 'treatment_done_at' => Util::now()]);
        $this->db->logEvent('treatment_completed', $p, $this->program()['completionRewardText']);
        $this->touch($id, true);
        return ['ok' => true, 'patient' => $this->db->patientBy('id', $id)];
    }
    public function redeemCompletion(string $id): array
    {
        $p = $this->db->patientBy('id', $id);
        if (!$p) return ['ok' => false, 'code' => 404, 'error' => 'المريض مش موجود.'];
        if ($p['completion_status'] !== 'ready') return ['ok' => false, 'code' => 400, 'error' => 'مفيش هدية إنهاء علاج جاهزة للصرف.'];
        $this->db->updatePatient($id, ['completion_status' => 'redeemed', 'completions_redeemed' => (int)$p['completions_redeemed'] + 1]);
        $this->db->logEvent('completion_redeemed', $p, $this->program()['completionRewardText']);
        $this->touch($id, true);
        return ['ok' => true, 'patient' => $this->db->patientBy('id', $id)];
    }
    /** Undo a mistaken grant (only while it has not been redeemed). */
    public function cancelCompletion(string $id): array
    {
        $p = $this->db->patientBy('id', $id);
        if (!$p) return ['ok' => false, 'code' => 404, 'error' => 'المريض مش موجود.'];
        if ($p['completion_status'] !== 'ready') return ['ok' => false, 'code' => 400, 'error' => 'مفيش هدية جاهزة عشان تتلغي.'];
        $this->db->updatePatient($id, ['completion_status' => (int)$p['completions_redeemed'] > 0 ? 'redeemed' : 'none', 'treatment_done_at' => null]);
        $this->db->logEvent('completion_cancelled', $p, '');
        $this->touch($id, true);
        return ['ok' => true, 'patient' => $this->db->patientBy('id', $id)];
    }

    /* ---------- keeping passes in sync ---------- */
    /** Mark the pass as changed and tell the platforms. Returns what happened per platform. */
    public function touch(string $id, bool $pushNow): array
    {
        $this->db->updatePatient($id, ['updated_at' => Util::now()]);
        $p = $this->db->patientBy('id', $id);
        $out = ['apple' => null, 'google' => null];
        if (!$p || !$pushNow) return $out;
        try { $out['apple'] = Apple::pushSerial($this->db, $p['serial']); } catch (Throwable $e) { $out['apple'] = ['configured' => true, 'error' => 'exception']; }
        if (Config::googleEnabled() && $p['platform'] === 'android') {
            try { $r = Google::patchObject($p, $this->program()); $out['google'] = ['ok' => $r['ok'], 'status' => $r['status']]; }
            catch (Throwable $e) { $out['google'] = ['ok' => false, 'status' => 0]; }
        }
        return $out;
    }

    /* ---------- notifications ---------- */
    /**
     * @param string[] $ids
     * @return array{results:array,summary:array}
     */
    public function notify(array $ids, string $template): array
    {
        $template = Util::cleanText($template, 120);
        $results = []; $sum = ['sent' => 0, 'failed' => 0, 'no_card' => 0, 'unconfigured' => 0];
        $program = $this->program();
        foreach (array_slice(array_values(array_unique($ids)), 0, 500) as $id) {
            $p = $this->db->patientBy('id', (string)$id);
            if (!$p) continue;
            $res = ['id' => $p['id'], 'name' => $p['name'], 'status' => 'failed', 'apple' => null, 'google' => null];
            if ($p['pass_status'] !== 'active') { $res['status'] = 'no_card'; $sum['no_card']++; $results[] = $res; continue; }
            $isIos = $p['platform'] === 'ios'; $isAndroid = $p['platform'] === 'android';
            if (($isIos && !Config::appleEnabled()) || ($isAndroid && !Config::googleEnabled())) { $res['status'] = 'unconfigured'; $sum['unconfigured']++; $results[] = $res; continue; }

            $text = str_replace('{الاسم}', Util::firstName($p['name']), $template);
            // iOS only notifies when the field VALUE changes: make a repeated text differ.
            $shown = $text;
            if ($shown === (string)$p['message']) $shown .= ' (' . date('H:i') . ')';
            $this->db->updatePatient($p['id'], ['message' => $shown, 'message_at' => Util::now(), 'updated_at' => Util::now()]);
            $p = $this->db->patientBy('id', $p['id']);

            $sent = false;
            if ($isIos) {
                $res['apple'] = Apple::pushSerial($this->db, $p['serial']);
                $sent = $res['apple']['pushed'] > 0;
            }
            if ($isAndroid) {
                $r = Google::addMessage($p, (string)Config::get('clinic_name', 'العيادة'), $text);
                $res['google'] = ['ok' => $r['ok'], 'status' => $r['status'], 'reason' => $r['reason']];
                $sent = $r['ok'];
            }
            if ($sent) {
                $res['status'] = 'sent'; $sum['sent']++;
                $this->db->updatePatient($p['id'], ['last_notif_at' => Util::now()]);
                $this->db->logEvent('notification', $p, $text);
            } else {
                $sum['failed']++;
                $this->db->logEvent('notify_failed', $p, $text);
            }
            $results[] = $res;
        }
        return ['results' => $results, 'summary' => $sum];
    }

    /* ---------- platform events ---------- */
    /** @return int 201 new, 200 already registered */
    public function appleRegister(string $serial, string $device, string $pushToken): int
    {
        $p = $this->db->patientBy('serial', $serial);
        $existing = $this->db->one('SELECT push_token FROM apple_registrations WHERE device_id = ? AND serial = ?', [$device, $serial]);
        if ($existing) {
            if ($existing['push_token'] !== $pushToken) $this->db->run('UPDATE apple_registrations SET push_token = ? WHERE device_id = ? AND serial = ?', [$pushToken, $device, $serial]);
            return 200;
        }
        $this->db->run('INSERT INTO apple_registrations (device_id, serial, push_token, created_at) VALUES (?,?,?,?)', [$device, $serial, $pushToken, Util::now()]);
        if ($p) {
            // first device registered: the install link has done its job, close it
            $this->db->updatePatient($p['id'], ['pass_status' => 'active', 'platform' => 'ios', 'added_at' => Util::now(), 'removed_at' => null, 'install_open' => 0]);
            $this->db->logEvent('pass_added', $p, 'iPhone');
        }
        return 201;
    }
    public function appleUnregister(string $serial, string $device): void
    {
        $this->db->run('DELETE FROM apple_registrations WHERE device_id = ? AND serial = ?', [$device, $serial]);
        $p = $this->db->patientBy('serial', $serial);
        if ($p && $p['platform'] === 'ios' && !$this->db->registrationsFor($serial)) {
            $this->db->updatePatient($p['id'], ['pass_status' => 'removed', 'removed_at' => Util::now()]);
            $this->db->logEvent('pass_removed', $p, 'iPhone');
        }
    }

    /** Verified Google callback: eventType save|del. */
    public function googleEvent(array $msg): void
    {
        $nonce = (string)($msg['nonce'] ?? '');
        if ($nonce !== '') {
            if ($this->db->one('SELECT nonce FROM callbacks_seen WHERE nonce = ?', [$nonce])) return;   // duplicate delivery
            $this->db->run('INSERT INTO callbacks_seen (nonce, ts) VALUES (?,?)', [$nonce, Util::now()]);
            $this->db->run('DELETE FROM callbacks_seen WHERE ts < ?', [Util::now() - 7 * 86400000]);
        }
        $obj = (string)($msg['objectId'] ?? '');
        $prefix = Google::issuer() . '.';
        if (strpos($obj, $prefix) !== 0) return;
        $p = $this->db->patientBy('serial', substr($obj, strlen($prefix)));
        if (!$p) return;
        if (($msg['eventType'] ?? '') === 'save') {
            $this->db->updatePatient($p['id'], ['pass_status' => 'active', 'platform' => 'android', 'added_at' => Util::now(), 'removed_at' => null, 'install_open' => 0]);
            $this->db->logEvent('pass_added', $p, 'Android');
        } elseif (($msg['eventType'] ?? '') === 'del') {
            $this->db->updatePatient($p['id'], ['pass_status' => 'removed', 'removed_at' => Util::now()]);
            $this->db->logEvent('pass_removed', $p, 'Android');
        }
    }
}
