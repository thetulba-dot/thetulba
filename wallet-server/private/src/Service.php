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
            // behaviour: days without a visit before a patient counts as overdue / lost
            'overdueDays' => Util::clamp($d['overdueDays'] ?? 45, 7, 365, 45),
            'lostDays' => Util::clamp($d['lostDays'] ?? 120, 14, 730, 120),
        ];
    }
    public function program(): array
    {
        $saved = $this->db->getSetting('program');
        return is_array($saved) ? array_merge($this->defaultProgram(), $this->sanitizeProgram($saved)) : $this->defaultProgram();
    }
    public function sanitizeProgram(array $in, ?array $base = null): array
    {
        $d = array_merge($this->defaultProgram(), $base ?? []);
        $out = [
            'stampsPerVisit' => Util::clamp($in['stampsPerVisit'] ?? $d['stampsPerVisit'], 1, 5, $d['stampsPerVisit']),
            'rewardAt' => Util::clamp($in['rewardAt'] ?? $d['rewardAt'], 2, 50, $d['rewardAt']),
            'rewardText' => Util::cleanText((string)($in['rewardText'] ?? ''), 80) ?: $d['rewardText'],
            'cooldownHours' => Util::clamp($in['cooldownHours'] ?? $d['cooldownHours'], 0, 168, $d['cooldownHours']),
            'completionRewardText' => Util::cleanText((string)($in['completionRewardText'] ?? ''), 80) ?: $d['completionRewardText'],
            'overdueDays' => Util::clamp($in['overdueDays'] ?? $d['overdueDays'], 7, 365, $d['overdueDays']),
            'lostDays' => Util::clamp($in['lostDays'] ?? $d['lostDays'], 14, 730, $d['lostDays']),
        ];
        if ($out['lostDays'] <= $out['overdueDays']) $out['lostDays'] = min(730, $out['overdueDays'] * 2);
        return $out;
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
            'noContact' => (int)$p['no_contact'] === 1,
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
            'behavior' => $this->behavior(),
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
        if (($p['next_appt_at'] === null ? null : (int)$p['next_appt_at']) === $ts) return $p;   // unchanged: no new history row
        $now = Util::now();
        // an appointment changed or cleared before it happened is superseded (not a no-show)
        $this->db->run('UPDATE appointments SET superseded = 1 WHERE patient_id = ? AND superseded = 0 AND at > ?', [$id, $now]);
        if ($ts) {
            $this->db->run('INSERT INTO appointments (id, patient_id, at, created_at) VALUES (?,?,?,?)', [Util::rand(9), $id, $ts, $now]);
            $this->db->logEvent('appt_set', $p, $this->localDate($ts, 'Y-m-d H:i'));
        } elseif ($p['next_appt_at'] !== null) {
            $this->db->logEvent('appt_cleared', $p, '');
        }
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
        return $this->recordVisit($p);
    }
    /** Staff record a visit by patient (patient came without the card). */
    public function visitById(string $id): array
    {
        $p = $this->db->patientBy('id', $id);
        if (!$p) return ['ok' => false, 'error' => 'المريض مش موجود.'];
        return $this->recordVisit($p);
    }
    private function recordVisit(array $p): array
    {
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

    /* ---------- behaviour (computed over the full tables, never a recent-events window) ---------- */
    public function localDate(int $ms, string $fmt = 'Y-m-d'): string
    {
        $d = new DateTime('@' . (int)floor($ms / 1000));
        $d->setTimezone(new DateTimeZone((string)Config::get('timezone', 'Africa/Cairo')));
        return $d->format($fmt);
    }

    /**
     * What the system can actually observe: link opened, card added/removed (or iPhone updates turned off),
     * reception scans, appointments set, messages sent, an iPhone fetching the updated card.
     * It can NOT observe a patient opening the card or reading a message.
     */
    public function behavior(?int $now = null): array
    {
        $now = $now ?? Util::now();
        $day = 86400000; $pr = $this->program();
        $today = $this->localDate($now);
        $by = [];
        foreach ($this->db->all("SELECT patient_id, type, ts FROM events WHERE patient_id <> '' AND type IN ('visit','notification','link_opened','pass_fetched','pass_removed') ORDER BY ts") as $e) {
            $by[$e['patient_id']][$e['type']][] = (int)$e['ts'];
        }
        $appts = [];
        foreach ($this->db->all('SELECT patient_id, at FROM appointments WHERE superseded = 0 ORDER BY at') as $a) $appts[$a['patient_id']][] = (int)$a['at'];
        $contacts = [];
        foreach ($this->db->all('SELECT patient_id, ts, channel, outcome FROM contacts ORDER BY ts') as $c) $contacts[$c['patient_id']][] = ['ts' => (int)$c['ts'], 'channel' => $c['channel'], 'outcome' => $c['outcome']];
        $drift = ['missed' => 0, 'overdue' => 0, 'lost' => 0, 'dueSoon' => 0, 'noContact' => 0,
            'episodes' => ['total' => 0, 'returned' => 0, 'pending' => 0, 'notReturned' => 0]];

        $funnel = ['registered' => 0, 'openedLink' => 0, 'addedCard' => 0, 'firstVisit' => 0, 'returned' => 0];
        $segments = ['new' => 0, 'regular' => 0, 'overdue' => 0, 'lost' => 0, 'removed' => 0];
        $notify = ['sent' => 0, 'matured' => 0, 'visitWithin7d' => 0, 'iosSent' => 0, 'iosFetched' => 0, 'removedWithin2d' => 0];
        $ap = ['past' => 0, 'attended' => 0, 'noScan' => 0, 'upcoming' => 0];
        $per = [];
        foreach ($this->db->patients() as $p) {
            $id = $p['id']; $ev = $by[$id] ?? [];
            $visits = $ev['visit'] ?? []; $notifs = $ev['notification'] ?? [];
            $visitDays = [];
            foreach ($visits as $v) $visitDays[$this->localDate($v)] = true;
            $opened = !empty($ev['link_opened']) || $p['added_at'] !== null;
            $added = $p['added_at'] !== null || $p['pass_status'] !== 'none';
            $nVisits = (int)$p['visits'];
            $funnel['registered']++;
            if ($opened) $funnel['openedLink']++;
            if ($added) $funnel['addedCard']++;
            if ($nVisits >= 1) $funnel['firstVisit']++;
            if ($nVisits >= 2) $funnel['returned']++;

            // appointments: attended = a scan on the same local day; otherwise "no check-in recorded"
            $past = 0; $missed = 0; $upcoming = null; $lastPast = null;
            foreach ($appts[$id] ?? [] as $at) {
                $d = $this->localDate($at);
                if ($d >= $today) { if ($at >= $now && $upcoming === null) $upcoming = $at; continue; }
                $past++; $att = isset($visitDays[$d]);
                if (!$att) $missed++;
                $lastPast = ['at' => $at, 'attended' => $att];
            }
            $ap['past'] += $past; $ap['attended'] += $past - $missed; $ap['noScan'] += $missed; if ($upcoming !== null) $ap['upcoming']++;

            // messages: correlation only (a visit within 7 days after), counted once 7 days have passed
            $lastNotif = null;
            foreach ($notifs as $n) {
                $notify['sent']++;
                $after = false; foreach ($visits as $v) if ($v > $n && $v <= $n + 7 * $day) { $after = true; break; }
                if ($n + 7 * $day <= $now) { $notify['matured']++; if ($after) $notify['visitWithin7d']++; }
                if ($p['platform'] === 'ios') {
                    $notify['iosSent']++;
                    foreach ($ev['pass_fetched'] ?? [] as $f) if ($f >= $n && $f <= $n + 2 * 3600000) { $notify['iosFetched']++; break; }
                }
                foreach ($ev['pass_removed'] ?? [] as $r) if ($r >= $n && $r <= $n + 2 * $day) { $notify['removedWithin2d']++; break; }
                $lastNotif = ['at' => $n, 'visitAfter' => $after];
            }

            $last = $p['last_visit_at'] !== null ? (int)$p['last_visit_at'] : null;
            $since = $last !== null ? (int)floor(($now - $last) / $day) : null;
            $missedOpen = $lastPast && !$lastPast['attended'] && !($last !== null && $last > $lastPast['at']);   // a later visit clears it
            if ($p['pass_status'] === 'removed') $seg = 'removed';
            elseif ($nVisits === 0) $seg = 'new';
            elseif ($since !== null && $since >= $pr['lostDays']) $seg = 'lost';
            elseif (($missedOpen && $upcoming === null) || ($since !== null && $since >= $pr['overdueDays'] && $upcoming === null)) $seg = 'overdue';
            else $seg = 'regular';
            $segments[$seg]++;

            // drifting away: anchored on the last visit (or registration), whatever the card status
            $anchor = $last ?? (int)$p['created_at'];
            $dAnchor = (int)floor(($now - $anchor) / $day);
            $reason = null;
            if ($upcoming === null) {
                if ($dAnchor >= $pr['lostDays']) $reason = 'lost';
                elseif ($dAnchor >= $pr['overdueDays']) $reason = 'overdue';
                elseif ($missedOpen) $reason = 'missed';
            }
            $dueSoon = $reason === null && $upcoming === null && $dAnchor >= $pr['overdueDays'] - 7;
            $noContact = (int)$p['no_contact'] === 1;
            if ($noContact) { if ($reason !== null) $drift['noContact']++; }
            else { if ($reason !== null) $drift[$reason]++; if ($dueSoon) $drift['dueSoon']++; }
            // outcome per episode: one episode = the contacts made in one gap between visits
            $eps = [];
            foreach ($contacts[$id] ?? [] as $c) {
                $gap = (int)$p['created_at'];
                foreach ($visits as $v) if ($v < $c['ts']) $gap = $v;
                if (!isset($eps[$gap])) $eps[$gap] = $c['ts'];
            }
            $inGap = 0;
            foreach ($eps as $gap => $first) {
                $drift['episodes']['total']++;
                $back = false; foreach ($visits as $v) if ($v > $first) { $back = true; break; }
                if ($back) $drift['episodes']['returned']++;
                elseif ($now - $first < 30 * $day) $drift['episodes']['pending']++;
                else $drift['episodes']['notReturned']++;
            }
            foreach ($contacts[$id] ?? [] as $c) if ($c['ts'] > $anchor) $inGap++;
            $lc = $contacts[$id] ?? []; $lastContact = $lc ? end($lc) : null;

            $per[$id] = [
                'drift' => $reason, 'daysSinceAnchor' => $dAnchor, 'dueSoon' => $dueSoon, 'neverVisited' => $last === null,
                'lastContact' => $lastContact, 'contactsSinceLastVisit' => $inGap, 'noContact' => $noContact,
                'segment' => $seg, 'daysSinceVisit' => $since, 'linkOpened' => $opened,
                'pastAppts' => $past, 'missedAppts' => $missed, 'lastApptMissed' => (bool)$missedOpen,
                'upcomingAppt' => $upcoming, 'lastNotifAt' => $lastNotif['at'] ?? null, 'visitAfterLastNotif' => $lastNotif['visitAfter'] ?? null,
            ];
        }
        return ['thresholds' => ['overdueDays' => $pr['overdueDays'], 'lostDays' => $pr['lostDays']],
            'funnel' => $funnel, 'segments' => $segments, 'notify' => $notify, 'appointments' => $ap, 'drift' => $drift, 'patients' => $per];
    }

    /* ---------- follow-up of drifting patients ---------- */
    const CHANNELS = ['call', 'whatsapp', 'wallet'];
    const OUTCOMES = ['booked', 'no_answer', 'declined', 'message_sent'];
    private function addContactRow(string $id, string $channel, string $outcome): void
    {
        $this->db->run('INSERT INTO contacts (id, patient_id, ts, channel, outcome) VALUES (?,?,?,?,?)', [Util::rand(9), $id, Util::now(), $channel, $outcome]);
    }
    /** Staff log a follow-up they actually made. "declined" stops all further contact until undone. */
    public function addContact(string $id, string $channel, string $outcome): array
    {
        $p = $this->db->patientBy('id', $id);
        if (!$p) return ['ok' => false, 'code' => 404, 'error' => 'المريض مش موجود.'];
        if (!in_array($channel, ['call', 'whatsapp'], true) || !in_array($outcome, self::OUTCOMES, true)) return ['ok' => false, 'code' => 400, 'error' => 'نوع التواصل أو النتيجة غير صحيحة.'];
        if ((int)$p['no_contact'] === 1) return ['ok' => false, 'code' => 400, 'error' => 'المريض طلب ما نتواصلش معاه.'];
        $this->addContactRow($id, $channel, $outcome);
        if ($outcome === 'declined') $this->db->updatePatient($id, ['no_contact' => 1]);
        $ch = ['call' => 'اتصال', 'whatsapp' => 'واتساب'][$channel];
        $oc = ['booked' => 'حجز موعد', 'no_answer' => 'ما ردش', 'declined' => 'طلب ما نتواصلش', 'message_sent' => 'اتبعتت رسالة'][$outcome];
        $this->db->logEvent('contact', $p, $ch . ' — ' . $oc);
        return ['ok' => true, 'patient' => $this->db->patientBy('id', $id)];
    }
    public function allowContact(string $id): array
    {
        $p = $this->db->patientBy('id', $id);
        if (!$p) return ['ok' => false, 'code' => 404, 'error' => 'المريض مش موجود.'];
        $this->db->updatePatient($id, ['no_contact' => 0]);
        $this->db->logEvent('contact_allowed', $p, '');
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
    public function notify(array $ids, string $template, bool $winback = false): array
    {
        $template = Util::cleanText($template, 120);
        $results = []; $sum = ['sent' => 0, 'failed' => 0, 'no_card' => 0, 'unconfigured' => 0, 'opted_out' => 0];
        $program = $this->program();
        foreach (array_slice(array_values(array_unique($ids)), 0, 500) as $id) {
            $p = $this->db->patientBy('id', (string)$id);
            if (!$p) continue;
            $res = ['id' => $p['id'], 'name' => $p['name'], 'status' => 'failed', 'apple' => null, 'google' => null];
            if ((int)$p['no_contact'] === 1) { $res['status'] = 'opted_out'; $sum['opted_out']++; $results[] = $res; continue; }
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
                if ($winback) $this->addContactRow($p['id'], 'wallet', 'message_sent');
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
