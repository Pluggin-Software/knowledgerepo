<?php
declare(strict_types=1);

namespace estuaries_modules\KnowledgeRepo;

use Closure;

/**
 * Outside shares (3.16.0): an article or a folder opened, view only, to
 * someone with no account here.
 *
 * A guest share names one outside address (mdsg_krepo_external.kind 'guest');
 * 3.17.0 adds 'link', anyone with the link. A guest's token is never
 * stored, logged or bound to a statement: only its SHA-256 is, so a copy of
 * the table opens nothing. An open link's token is also kept SEALED with this
 * server's key (token_sealed), so it can be copied again; a copy of the table
 * on another server still opens nothing.
 *
 * Everything that grants access is checked here, live, on every call: the
 * share is not revoked and not expired, the article is not deleted, a folder
 * still holds the article NOW, and the share's creator may still manage what
 * they shared. That last rule belongs to KnowledgeRepo (the 3.5.0 sharing
 * rules), so the module hands it in as a closure rather than this class
 * knowing them.
 *
 * Times come from an injected clock, as estuaries\Flood's do, and are bound
 * to every comparison — the database's NOW() is never asked — so a test fixes
 * the moment and names no date.
 *
 * Not a request handler: it declares no REQUEST_METHODS, so PostRouter never
 * reaches it. KnowledgeRepo's own handlers call it after their own checks.
 */
final class ExternalShares
{
    /** The expiry choices the dialog offers, in days. */
    public const EXPIRY_DAYS = [7, 30, 90, 365];

    public const DEFAULT_DAYS = 30;

    /** What can be shared. */
    private const TARGETS = ['article', 'category'];

    private Closure $clock;

    /**
     * @param object        $db    estuaries\DB (or a test double)
     * @param ?Closure      $clock returns unix time; injectable so a test never names a date
     */
    public function __construct(private object $db, ?Closure $clock = null)
    {
        $this->clock = $clock ?? static fn(): int => time();
    }

    /** 32 random bytes, base64url, no padding: 43 characters. */
    public static function new_token(): string
    {
        return rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
    }

    /** What is stored in place of a token. */
    public static function hash(string $token): string
    {
        return hash('sha256', $token);
    }

    /**
     * Share a target with an outside address, or renew the share that address
     * already has: one row per target and address, whatever happens to it.
     *
     * A renewal un-revokes the row, gives it a NEW token (the old link stops
     * working) and a new expiry, and records the person inviting now as its
     * creator — they are the one vouching for it, so a share first made by
     * someone who has since lost access comes back to life under them.
     *
     * @return array{id:int, token:string, renewed:bool} the token, to put in the invitation and nowhere else
     */
    public function invite_guest(string $target_type, int $target_id, string $email, int $days, int $created_by): array
    {
        $type    = self::target_type($target_type);
        $email   = self::email($email);
        $expires = $this->expiry($days);
        $token   = self::new_token();
        $hash    = self::hash($token);

        $existing = $this->db->select(
            "SELECT mdsg_krepo_external_id FROM mdsg_krepo_external
              WHERE kind = 'guest' AND target_type = :type AND target_id = :target AND email = :email
              LIMIT 1",
            ['type' => $type, 'target' => $target_id, 'email' => $email]
        );
        $id = (int) ($existing[0]['mdsg_krepo_external_id'] ?? 0);

        if ($id > 0) {
            $this->db->update(
                "UPDATE mdsg_krepo_external
                    SET token_hash = :hash, expires_at = :expires, created_by = :by,
                        revoked_at = NULL, revoked_by = NULL
                  WHERE mdsg_krepo_external_id = :id",
                ['hash' => $hash, 'expires' => $expires, 'by' => $created_by, 'id' => $id]
            );

            return ['id' => $id, 'token' => $token, 'renewed' => true];
        }

        $new = $this->db->insert(
            "INSERT INTO mdsg_krepo_external
                (kind, target_type, target_id, email, token_hash, created_by, expires_at)
             VALUES ('guest', :type, :target, :email, :token_hash, :created_by, :expires_at)",
            [
                'type'       => $type,
                'target'     => $target_id,
                'email'      => $email,
                'token_hash' => $hash,
                'created_by' => $created_by,
                'expires_at' => $expires,
            ],
            true
        );

        return ['id' => (int) $new, 'token' => $token, 'renewed' => false];
    }

    /** Withdraw a share. Already withdrawn keeps its first stamp. */
    public function revoke(int $id, int $by): void
    {
        $this->db->update(
            "UPDATE mdsg_krepo_external SET revoked_at = :now, revoked_by = :by
              WHERE mdsg_krepo_external_id = :id AND revoked_at IS NULL",
            ['now' => $this->stamp(0), 'by' => $by, 'id' => $id]
        );
    }

    /**
     * Move a share's expiry to $days from now; the token is unchanged.
     *
     * $by, when given, is the manager renewing it, who takes the share over
     * as its creator, as a re-invite does: a share first made by someone who
     * has since lost access is renewed to work again, not merely to look
     * renewed while guest_may_read() still refuses it.
     */
    public function renew(int $id, int $days, ?int $by = null): void
    {
        if ($by !== null) {
            $this->db->update(
                'UPDATE mdsg_krepo_external SET expires_at = :expires, created_by = :by WHERE mdsg_krepo_external_id = :id',
                ['expires' => $this->expiry($days), 'by' => $by, 'id' => $id]
            );

            return;
        }

        $this->db->update(
            'UPDATE mdsg_krepo_external SET expires_at = :expires WHERE mdsg_krepo_external_id = :id',
            ['expires' => $this->expiry($days), 'id' => $id]
        );
    }

    /**
     * The guests on a target, for the share dialog: live ones, and expired
     * ones not withdrawn (so they can be renewed).
     *
     * @return list<array{id:int, email:string, expires_at:string, last_used_at:?string, expired:bool, created_by:int}>
     */
    public function guests_for(string $target_type, int $target_id): array
    {
        $rows = $this->db->select(
            "SELECT mdsg_krepo_external_id, email, expires_at, last_used_at, revoked_at, created_by
               FROM mdsg_krepo_external
              WHERE kind = 'guest' AND target_type = :type AND target_id = :target
                AND revoked_at IS NULL
              ORDER BY email, mdsg_krepo_external_id",
            ['type' => self::target_type($target_type), 'target' => $target_id]
        ) ?: [];

        $now = $this->stamp(0);
        $out = [];
        foreach ($rows as $row) {
            if (!empty($row['revoked_at'])) {
                continue;
            }
            $out[] = [
                'id'           => (int) $row['mdsg_krepo_external_id'],
                'email'        => (string) $row['email'],
                'expires_at'   => (string) $row['expires_at'],
                'last_used_at' => $row['last_used_at'] ?? null,
                'expired'      => (string) $row['expires_at'] <= $now,
                'created_by'   => (int) ($row['created_by'] ?? 0),
            ];
        }

        return $out;
    }

    /** The live guest share a token opens, or null: missing, withdrawn or expired. */
    public function find_guest_by_token(string $token): ?array
    {
        if ($token === '') {
            return null;
        }

        $rows = $this->db->select(
            "SELECT * FROM mdsg_krepo_external
              WHERE token_hash = :hash AND kind = 'guest'
                AND revoked_at IS NULL AND expires_at > :now
              LIMIT 1",
            ['hash' => self::hash($token), 'now' => $this->stamp(0)]
        ) ?: [];

        $row = $rows[0] ?? null;

        return is_array($row) && $this->is_live($row) ? $row : null;
    }

    /**
     * The id of a live guest share that lets $email read the article now, or
     * null. A share covers the article directly, or through a folder it is
     * filed in at this moment; the article must not be deleted; and the share's
     * creator must still be able to manage it ($creator_may_manage, given the
     * share row).
     *
     * @param Closure(array):bool $creator_may_manage
     */
    public function guest_may_read(string $email, int $article_id, Closure $creator_may_manage): ?int
    {
        $email = strtolower(trim($email));
        if ($email === '' || $article_id < 1) {
            return null;
        }

        $article = $this->db->select(
            'SELECT deleted FROM mdsg_krepo WHERE mdsg_krepo_id = :article LIMIT 1',
            ['article' => $article_id],
            true
        );
        if (!is_array($article) || !array_key_exists('deleted', $article) || (int) $article['deleted'] !== 0) {
            return null;
        }

        foreach ($this->live_for($email) as $row) {
            $covers = false;
            if ($row['target_type'] === 'article') {
                $covers = (int) $row['target_id'] === $article_id;
            } elseif ($row['target_type'] === 'category') {
                $covers = $this->folder_holds((int) $row['target_id'], $article_id);
            }

            if ($covers && $creator_may_manage($row)) {
                return (int) $row['mdsg_krepo_external_id'];
            }
        }

        return null;
    }

    /**
     * The live folder shares for $email whose folder still exists and whose
     * creator may still manage it, each with the folder's title as folder_title.
     *
     * @param Closure(array):bool $creator_may_manage
     * @return list<array<string,mixed>>
     */
    public function guest_folders(string $email, Closure $creator_may_manage): array
    {
        $rows = $this->db->select(
            "SELECT e.*, c.title AS folder_title
               FROM mdsg_krepo_external e
               JOIN mdsg_krepo_cats c ON c.mdsg_krepo_cats_id = e.target_id AND COALESCE(c.deleted, 0) = 0
              WHERE e.kind = 'guest' AND e.email = :email AND e.target_type = 'category'
                AND e.revoked_at IS NULL AND e.expires_at > :now
              ORDER BY c.title, e.mdsg_krepo_external_id",
            ['email' => strtolower(trim($email)), 'now' => $this->stamp(0)]
        ) ?: [];

        $out = [];
        foreach ($rows as $row) {
            if ($row['target_type'] === 'category' && $this->is_live($row) && $creator_may_manage($row)) {
                $out[] = $row;
            }
        }

        return $out;
    }

    /** Record an outside view (append-only) and stamp the share's last use. */
    public function log_view(int $external_id, ?int $article_id, string $ip, string $user_agent): void
    {
        $this->db->insert(
            'INSERT INTO mdsg_krepo_external_log (external_id, article_id, ip, user_agent)
             VALUES (:id, :article, :ip, :ua)',
            [
                'id'      => $external_id,
                'article' => $article_id,
                'ip'      => mb_substr($ip, 0, 45),
                'ua'      => mb_substr($user_agent, 0, 255),
            ]
        );

        $this->db->update(
            'UPDATE mdsg_krepo_external SET last_used_at = :now WHERE mdsg_krepo_external_id = :id',
            ['now' => $this->stamp(0), 'id' => $external_id]
        );
    }

    /* ------------------------------------------------------------------
     * OPEN LINKS (3.17.0): anyone with the link
     *
     * A target has at most one live link; making one withdraws whatever link
     * the target had. Its token is stored twice: hashed, for the lookup, and
     * SEALED by the caller (estuaries\Secrets, this server's key) so a reader
     * can be handed the link again (Copy public link). This class never sees a
     * key: $seal turns the token into the sealed string.
     * ---------------------------------------------------------------- */

    /** A link password is 8 to 72 BYTES: bcrypt reads no further than 72. */
    public const LINK_PASSWORD_MIN = 8;

    public const LINK_PASSWORD_MAX_BYTES = 72;

    /** Why a link password will not do, or null when it will. */
    public static function link_password_problem(string $password): ?string
    {
        if (strlen($password) < self::LINK_PASSWORD_MIN) {
            return 'A link password needs at least ' . self::LINK_PASSWORD_MIN . ' characters.';
        }
        if (strlen($password) > self::LINK_PASSWORD_MAX_BYTES) {
            return 'A link password can be at most ' . self::LINK_PASSWORD_MAX_BYTES . ' characters (fewer with accents or symbols).';
        }

        return null;
    }

    /**
     * Make the target's open link, withdrawing any it had (revoked_by
     * $created_by, its sealed copy cleared), in one transaction.
     *
     * The password: $password when one is given; otherwise, with
     * $keep_password, the hash of the link being replaced (so "Make a new
     * link" keeps it); otherwise none.
     *
     * At most one link stays live, even if two admins make one at once: the
     * old ones are withdrawn before the insert, and any other live link on
     * the target is withdrawn again after it.
     *
     * @param ?string                 $password plain; null or '' for none, else 8 to 72 bytes
     * @param Closure(string):string  $seal     the token, sealed with this server's key
     * @return array{id:int, token:string}
     */
    public function create_link(string $target_type, int $target_id, int $days, ?string $password, int $created_by, Closure $seal, bool $keep_password = false): array
    {
        $type    = self::target_type($target_type);
        $expires = $this->expiry($days);
        $pw_hash = null;

        if ($password !== null && $password !== '') {
            $problem = self::link_password_problem($password);
            if ($problem !== null) {
                throw new \InvalidArgumentException($problem);
            }
            $pw_hash = password_hash($password, PASSWORD_DEFAULT);
        }

        $token  = self::new_token();
        $sealed = (string) $seal($token);
        if ($sealed === '' || $sealed === $token) {
            throw new \RuntimeException('The link token could not be sealed.');
        }

        //a caller already in a transaction keeps it, and commits it
        $own = $this->db->begin_transaction();

        try {
            if ($pw_hash === null && $keep_password) {
                $old = $this->db->select(
                    "SELECT password_hash FROM mdsg_krepo_external
                      WHERE kind = 'link' AND target_type = :type AND target_id = :target
                        AND revoked_at IS NULL AND expires_at > :now
                      ORDER BY mdsg_krepo_external_id DESC
                      LIMIT 1",
                    ['type' => $type, 'target' => $target_id, 'now' => $this->stamp(0)],
                    true
                );
                $pw_hash = is_array($old) && !empty($old['password_hash']) ? (string) $old['password_hash'] : null;
            }

            //live only: an already-expired link is left for prune() to sweep
            //on its own schedule, rather than re-stamped revoked today, which
            //would restart its 90-day clock and show it as freshly "(revoked)"
            $this->db->update(
                "UPDATE mdsg_krepo_external
                    SET revoked_at = :now, revoked_by = :by, token_sealed = NULL
                  WHERE kind = 'link' AND target_type = :type AND target_id = :target
                    AND revoked_at IS NULL AND expires_at > :now",
                ['now' => $this->stamp(0), 'by' => $created_by, 'type' => $type, 'target' => $target_id]
            );

            $id = (int) $this->db->insert(
                "INSERT INTO mdsg_krepo_external
                    (kind, target_type, target_id, email, token_hash, token_sealed, password_hash, created_by, expires_at)
                 VALUES ('link', :type, :target, NULL, :token_hash, :token_sealed, :password_hash, :created_by, :expires_at)",
                [
                    'type'          => $type,
                    'target'        => $target_id,
                    'token_hash'    => self::hash($token),
                    'token_sealed'  => $sealed,
                    'password_hash' => $pw_hash,
                    'created_by'    => $created_by,
                    'expires_at'    => $expires,
                ],
                true
            );

            if ($id < 1) {
                throw new \RuntimeException('The link could not be saved.');
            }

            //another admin's link made in the same moment: this one wins.
            //Live only, for the same reason as the withdrawal above.
            $this->db->update(
                "UPDATE mdsg_krepo_external
                    SET revoked_at = :now, revoked_by = :by, token_sealed = NULL
                  WHERE kind = 'link' AND target_type = :type AND target_id = :target
                    AND revoked_at IS NULL AND expires_at > :now AND mdsg_krepo_external_id <> :id",
                ['now' => $this->stamp(0), 'by' => $created_by, 'type' => $type, 'target' => $target_id, 'id' => $id]
            );

            if ($own) {
                $this->db->commit();
            }
        } catch (\Throwable $e) {
            if ($own) {
                $this->db->roll_back();
            }
            throw $e;
        }

        return ['id' => $id, 'token' => $token];
    }

    /** Withdraw an open link and drop its sealed copy. Already withdrawn keeps its first stamp. */
    public function revoke_link(int $id, int $by): void
    {
        $this->db->update(
            "UPDATE mdsg_krepo_external SET revoked_at = :now, revoked_by = :by, token_sealed = NULL
              WHERE mdsg_krepo_external_id = :id AND kind = 'link' AND revoked_at IS NULL",
            ['now' => $this->stamp(0), 'by' => $by, 'id' => $id]
        );
    }

    /**
     * The target's live open link (not withdrawn, not expired), or null.
     * Whether its creator may still vouch for it is the caller's to ask.
     *
     * @return array{id:int, expires_at:string, has_password:bool, created_by:int, token_sealed:?string, last_used_at:?string, views:int, target_type:string, target_id:int}|null
     */
    public function live_link_for(string $target_type, int $target_id): ?array
    {
        $rows = $this->db->select(
            "SELECT e.*, (SELECT COUNT(*) FROM mdsg_krepo_external_log l WHERE l.external_id = e.mdsg_krepo_external_id) AS views
               FROM mdsg_krepo_external e
              WHERE e.kind = 'link' AND e.target_type = :type AND e.target_id = :target
                AND e.revoked_at IS NULL AND e.expires_at > :now
              ORDER BY e.mdsg_krepo_external_id DESC
              LIMIT 1",
            ['type' => self::target_type($target_type), 'target' => $target_id, 'now' => $this->stamp(0)]
        ) ?: [];

        $row = $rows[0] ?? null;
        if (!is_array($row) || ($row['kind'] ?? 'link') !== 'link' || !$this->is_live($row)) {
            return null;
        }

        return [
            'id'           => (int) $row['mdsg_krepo_external_id'],
            'expires_at'   => (string) $row['expires_at'],
            'has_password' => !empty($row['password_hash']),
            'created_by'   => (int) ($row['created_by'] ?? 0),
            'token_sealed' => isset($row['token_sealed']) && $row['token_sealed'] !== '' ? (string) $row['token_sealed'] : null,
            'last_used_at' => $row['last_used_at'] ?? null,
            'views'        => (int) ($row['views'] ?? 0),
            'target_type'  => (string) ($row['target_type'] ?? $target_type),
            'target_id'    => (int) ($row['target_id'] ?? $target_id),
        ];
    }

    /** The live open link a token opens, or null: missing, withdrawn, expired or a guest's. */
    public function find_link_by_token(string $token): ?array
    {
        if ($token === '') {
            return null;
        }

        $rows = $this->db->select(
            "SELECT * FROM mdsg_krepo_external
              WHERE token_hash = :hash AND kind = 'link'
                AND revoked_at IS NULL AND expires_at > :now
              LIMIT 1",
            ['hash' => self::hash($token), 'now' => $this->stamp(0)]
        ) ?: [];

        $row = $rows[0] ?? null;

        return is_array($row) && ($row['kind'] ?? '') === 'link' && $this->is_live($row) ? $row : null;
    }

    /**
     * The live open link with this id (not withdrawn, not expired), or null:
     * what a link visitor's session names, read again on every request.
     */
    public function find_link_by_id(int $link_id): ?array
    {
        if ($link_id < 1) {
            return null;
        }

        $row = $this->db->select(
            "SELECT * FROM mdsg_krepo_external
              WHERE mdsg_krepo_external_id = :id AND kind = 'link'
                AND revoked_at IS NULL AND expires_at > :now
              LIMIT 1",
            ['id' => $link_id, 'now' => $this->stamp(0)],
            true
        );

        return is_array($row) && ($row['kind'] ?? '') === 'link'
            && (int) ($row['mdsg_krepo_external_id'] ?? 0) === $link_id
            && $this->is_live($row) ? $row : null;
    }

    /**
     * May open link $link_id read the article now? The link is live; it names
     * the article, or a folder the article is filed in directly at this moment
     * (not a subfolder); the article is not deleted; and the link's creator
     * may still vouch for it ($creator_may_manage, given the link row).
     *
     * @param Closure(array):bool $creator_may_manage
     */
    public function link_may_read(int $link_id, int $article_id, Closure $creator_may_manage): bool
    {
        if ($link_id < 1 || $article_id < 1) {
            return false;
        }

        $row = $this->db->select(
            "SELECT * FROM mdsg_krepo_external
              WHERE mdsg_krepo_external_id = :id AND kind = 'link'
                AND revoked_at IS NULL AND expires_at > :now
              LIMIT 1",
            ['id' => $link_id, 'now' => $this->stamp(0)],
            true
        );
        if (!is_array($row) || ($row['kind'] ?? '') !== 'link' || !$this->is_live($row)) {
            return false;
        }

        $article = $this->db->select(
            'SELECT deleted FROM mdsg_krepo WHERE mdsg_krepo_id = :article LIMIT 1',
            ['article' => $article_id],
            true
        );
        if (!is_array($article) || !array_key_exists('deleted', $article) || (int) $article['deleted'] !== 0) {
            return false;
        }

        $covers = match ($row['target_type'] ?? '') {
            'article'  => (int) $row['target_id'] === $article_id,
            'category' => $this->folder_holds((int) $row['target_id'], $article_id),
            default    => false,
        };

        return $covers && $creator_may_manage($row);
    }

    /**
     * The live share (any kind) with this id, or null: what the Shared
     * outside screen's Revoke button acts on, re-checked here rather than
     * trusted from the request.
     */
    public function find_live_by_id(int $id): ?array
    {
        if ($id < 1) {
            return null;
        }

        $row = $this->db->select(
            "SELECT * FROM mdsg_krepo_external WHERE mdsg_krepo_external_id = :id
              AND revoked_at IS NULL AND expires_at > :now LIMIT 1",
            ['id' => $id, 'now' => $this->stamp(0)],
            true
        );

        return is_array($row) && (int) ($row['mdsg_krepo_external_id'] ?? 0) === $id && $this->is_live($row) ? $row : null;
    }

    /* ------------------------------------------------------------------
     * NIGHTLY MAINTENANCE (3.17.0)
     * ---------------------------------------------------------------- */

    /**
     * The nightly sweep, and the Task 1 review item it closes:
     *
     *  - a LIVE link whose creator can no longer vouch for it
     *    ($link_creator_may_manage, KnowledgeRepo::link_creator_may_manage())
     *    is withdrawn now, its sealed token dropped — otherwise it comes back
     *    to life on its own the moment the role or the ownership returns;
     *  - an EXPIRED link's sealed token is dropped immediately, not only once
     *    the row itself is swept away 90 days later;
     *  - a share revoked, or expired and never renewed, more than 90 days ago
     *    is deleted, with its view log;
     *  - every share's view log — live ones included — is trimmed to the last
     *    year, so a share kept open for a long time does not keep every view
     *    of it forever.
     *
     * Counted before it is changed (COUNT first — DB::update()/delete() answer
     * only whether the statement ran), so the summary is a true count rather
     * than "1" or "0" dressed up as one.
     *
     * $link_creator_may_manage is null when the caller could not resolve the
     * [Knowledge Repo] Admin role id (KnowledgeRepo::cron_prune_external()
     * passes null rather than a closure built on a 0/missing id, since
     * holds_admin_role() falling back to roles 1 and 2 alone would then fail
     * for every plain KR admin, and step 1 is irreversible). Null SKIPS step
     * 1 entirely — not even the SELECT runs, and nothing is revoked — rather
     * than running it with a closure that would answer every row wrong.
     *
     * @param ?Closure(array):bool $link_creator_may_manage KnowledgeRepo::link_creator_may_manage(), or null to skip step 1
     * @return array{links_revoked:int, links_unsealed:int, rows_deleted:int, rows_log_deleted:int, log_trimmed:int}
     */
    public function prune(?Closure $link_creator_may_manage): array
    {
        $now         = $this->stamp(0);
        $dead_before = $this->stamp(-90 * 86400);
        $log_before  = $this->stamp(-365 * 86400);

        //1) a live link its creator can no longer vouch for: withdrawn now,
        //   the same way the Shared outside screen's Revoke does — skipped
        //   entirely, SELECT included, when the caller has no working check
        $links_revoked = 0;
        if ($link_creator_may_manage !== null) {
            $live_links = $this->db->select(
                "SELECT * FROM mdsg_krepo_external WHERE kind = 'link' AND revoked_at IS NULL AND expires_at > :now",
                ['now' => $now]
            ) ?: [];

            foreach ($live_links as $row) {
                if (is_array($row) && !$link_creator_may_manage($row)) {
                    //0, the system — not the creator, who did not act here and
                    //whose own withdrawal of their own link this would otherwise
                    //look exactly like in any later "who revoked this" reading
                    $this->revoke_link((int) $row['mdsg_krepo_external_id'], 0);
                    $links_revoked++;
                }
            }
        }

        //2) an expired link's sealed token, dropped immediately rather than
        //   waiting for the row to be swept away
        $links_unsealed = (int) ($this->db->select(
            "SELECT COUNT(*) AS c FROM mdsg_krepo_external WHERE kind = 'link' AND token_sealed IS NOT NULL AND expires_at <= :now",
            ['now' => $now],
            true
        )['c'] ?? 0);

        $this->db->update(
            "UPDATE mdsg_krepo_external SET token_sealed = NULL
              WHERE kind = 'link' AND token_sealed IS NOT NULL AND expires_at <= :now",
            ['now' => $now]
        );

        //3) a share revoked, or expired and never renewed, more than 90 days
        //   ago: deleted, with its view log
        $rows_deleted = (int) ($this->db->select(
            "SELECT COUNT(*) AS c FROM mdsg_krepo_external
              WHERE (revoked_at IS NOT NULL AND revoked_at <= :cutoff)
                 OR (revoked_at IS NULL AND expires_at <= :cutoff)",
            ['cutoff' => $dead_before],
            true
        )['c'] ?? 0);

        $rows_log_deleted = (int) ($this->db->select(
            "SELECT COUNT(*) AS c FROM mdsg_krepo_external_log l
               JOIN mdsg_krepo_external e ON e.mdsg_krepo_external_id = l.external_id
              WHERE (e.revoked_at IS NOT NULL AND e.revoked_at <= :cutoff)
                 OR (e.revoked_at IS NULL AND e.expires_at <= :cutoff)",
            ['cutoff' => $dead_before],
            true
        )['c'] ?? 0);

        $this->db->delete(
            "DELETE l FROM mdsg_krepo_external_log l
               JOIN mdsg_krepo_external e ON e.mdsg_krepo_external_id = l.external_id
              WHERE (e.revoked_at IS NOT NULL AND e.revoked_at <= :cutoff)
                 OR (e.revoked_at IS NULL AND e.expires_at <= :cutoff)",
            ['cutoff' => $dead_before]
        );

        $this->db->delete(
            "DELETE FROM mdsg_krepo_external
              WHERE (revoked_at IS NOT NULL AND revoked_at <= :cutoff)
                 OR (revoked_at IS NULL AND expires_at <= :cutoff)",
            ['cutoff' => $dead_before]
        );

        //4) every share's view log trimmed to a year, live ones included
        $log_trimmed = (int) ($this->db->select(
            "SELECT COUNT(*) AS c FROM mdsg_krepo_external_log WHERE date_viewed <= :cutoff",
            ['cutoff' => $log_before],
            true
        )['c'] ?? 0);

        $this->db->delete(
            "DELETE FROM mdsg_krepo_external_log WHERE date_viewed <= :cutoff",
            ['cutoff' => $log_before]
        );

        return [
            'links_revoked'    => $links_revoked,
            'links_unsealed'   => $links_unsealed,
            'rows_deleted'     => $rows_deleted,
            'rows_log_deleted' => $rows_log_deleted,
            'log_trimmed'      => $log_trimmed,
        ];
    }

    // ---------------------------------------------------------------------

    /** @return list<array<string,mixed>> the address's guest shares that are live now */
    private function live_for(string $email): array
    {
        $rows = $this->db->select(
            "SELECT * FROM mdsg_krepo_external
              WHERE kind = 'guest' AND email = :email
                AND revoked_at IS NULL AND expires_at > :now
              ORDER BY mdsg_krepo_external_id",
            ['email' => $email, 'now' => $this->stamp(0)]
        ) ?: [];

        return array_values(array_filter($rows, fn($r) => is_array($r) && $this->is_live($r)));
    }

    /** Is the article filed in this folder now, and the folder not deleted? */
    private function folder_holds(int $folder_id, int $article_id): bool
    {
        $row = $this->db->select(
            'SELECT COUNT(*) AS c FROM mdsg_krepo_cats_lu lu
               JOIN mdsg_krepo_cats c ON c.mdsg_krepo_cats_id = lu.mdsg_krepo_cats_id AND COALESCE(c.deleted, 0) = 0
              WHERE lu.mdsg_krepo_cats_id = :folder AND lu.mdsg_krepo_id = :article',
            ['folder' => $folder_id, 'article' => $article_id],
            true
        );

        return (int) ($row['c'] ?? 0) > 0;
    }

    /**
     * Not withdrawn and not expired, checked again here and not left to the
     * SQL alone, so a query loosened by a refactor cannot open a share.
     */
    private function is_live(array $row): bool
    {
        return empty($row['revoked_at'])
            && isset($row['expires_at'])
            && (string) $row['expires_at'] > $this->stamp(0);
    }

    private function expiry(int $days): string
    {
        if (!in_array($days, self::EXPIRY_DAYS, true)) {
            throw new \InvalidArgumentException('An outside share lasts ' . implode(', ', self::EXPIRY_DAYS) . ' days.');
        }

        return $this->stamp($days * 86400);
    }

    /**
     * now + $offset seconds, as a DATETIME string, from the injected clock.
     *
     * Public so a caller sharing this instance — KnowledgeRepo's Shared
     * outside overview, which has no clock of its own — reads the same
     * "now" this class compares every row against, rather than a second,
     * separately-ticking time() of its own (a test that injects one clock
     * must see both halves agree).
     */
    public function stamp(int $offset): string
    {
        return date('Y-m-d H:i:s', (int) ($this->clock)() + $offset);
    }

    private static function target_type(string $type): string
    {
        if (!in_array($type, self::TARGETS, true)) {
            throw new \InvalidArgumentException('Only an article or a folder can be shared outside.');
        }

        return $type;
    }

    private static function email(string $email): string
    {
        $email = strtolower(trim($email));
        if ($email === '' || strlen($email) > 254 || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            throw new \InvalidArgumentException('That is not an email address.');
        }

        return $email;
    }
}
