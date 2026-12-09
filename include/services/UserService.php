<?php
declare(strict_types=1);
/**
 * Lumora Gallery — User Service
 *
 * Manages user accounts (CRUD) and delegates the permission framework to
 * GroupService. Roles are dynamic permission groups backed by
 * {PREFIX}groups/{PREFIX}group_permissions, seeded with three system groups
 * (admin, moderator, contributor) plus any admin-created custom groups.
 *
 * The ROLES/ROLE_LABELS/ROLE_PERMISSIONS constants below are legacy fallback
 * data GroupService uses only when the groups tables don't exist yet. New
 * code should call GroupService directly for anything group-related.
 *
 * Write methods return `true` on success or a human-readable error string
 * on failure, so callers can flash the message directly.
 *
 * @package    LumoraGallery
 * @subpackage Core
 * @author     Ariane
 * @copyright  Copyright (c) 2026 Ariane
 * @license    GPL-3.0-or-later <https://www.gnu.org/licenses/gpl-3.0>
 * @link       https://coding.unloved-heart.net/scripts/lumoragallery
 * @source     https://github.com/intothisshadow/LumoraGallery
 * @since      1.9.0
 * @see        GroupService Owns the permission-group framework this class delegates to.
 */

if (!defined('LUMORA_ENTRY')) exit('Direct access denied.');

class UserService
{
    // ── Role constants ────────────────────────────────────────────────────────

    /** Canonical list of valid role slugs (order is display priority). */
    const ROLES = ['admin', 'moderator', 'contributor'];

    /**
     * The built-in role slug exempt from the "Display Name cannot match
     * Username" guard (see usernameMatchesDisplayName()). Custom groups are
     * never exempt, even if functionally similar to contributor, since
     * groups are dynamic and there is no reliable way to compare their
     * privilege level to this one.
     */
    const LOWEST_PRIVILEGE_ROLE = 'contributor';

    /** Human-readable label for each role. */
    const ROLE_LABELS = [
        'admin'       => 'Administrator',
        'moderator'   => 'Moderator',
        'contributor' => 'Contributor',
    ];

    /**
     * Permissions granted to each role.
     *
     * Permissions represent capabilities that individual admin pages and AJAX
     * endpoints can gate on. The 'admin' role is granted every permission
     * implicitly — the explicit list here also serves as documentation and
     * makes the admin set machine-readable for future UI.
     *
     * @var array<string, list<string>>
     */
    const ROLE_PERMISSIONS = [
        'admin' => [
            'site_configuration',   // Admin → Configuration, Installation Settings
            'user_management',      // Admin → Users
            'manage_albums',        // Admin → Albums, Categories
            'manage_images',        // Admin → Images, Batch Add
            'moderate_comments',    // Future comment moderation page
            'maintenance_tools',    // Admin → Tools
            'batch_add',            // Admin → Batch Add
            'view_updates',         // Admin → Updates
        ],
        'moderator' => [
            'manage_albums',
            'manage_images',
            'moderate_comments',
            'maintenance_tools',
        ],
        'contributor' => [
            'batch_add',
            'edit_own_images',
            'manage_assigned_albums',
        ],
    ];

    // ── Permission helpers ────────────────────────────────────────────────────

    /**
     * Return true when the given role (group slug) has the named permission.
     * Delegates to GroupService, which falls back to the legacy
     * ROLE_PERMISSIONS map above on installations pending Migration0007.
     */
    public static function roleHasPermission(string $role, string $permission): bool
    {
        return GroupService::groupHasPermission($role, $permission);
    }

    /**
     * Return all permission slugs granted to a role (group slug). Delegates
     * to GroupService, which falls back to the legacy ROLE_PERMISSIONS map
     * above on installations pending Migration0007.
     *
     * @return list<string>
     */
    public static function getRolePermissions(string $role): array
    {
        return GroupService::getGroupPermissions($role);
    }

    /**
     * Return true when the currently logged-in user has the named permission.
     * Returns false when no user is logged in.
     */
    public static function currentUserHasPermission(string $permission): bool
    {
        $user = lumora_current_user();
        if ($user === null) {
            return false;
        }
        return self::roleHasPermission((string) ($user['role'] ?? ''), $permission);
    }

    // ── Input validation helpers ──────────────────────────────────────────────

    /**
     * Validate a username string.
     *
     * @return true|string  true on success, error message on failure.
     */
    public static function validateUsername(string $username): true|string
    {
        if ($username === '') {
            return 'Username cannot be empty.';
        }
        if (!preg_match('/^[a-zA-Z0-9_.\-]{2,50}$/', $username)) {
            return 'Username may only contain letters, digits, underscores, hyphens, '
                 . 'and dots, and must be 2–50 characters.';
        }
        return true;
    }

    /**
     * Validate a password string.
     *
     * @return true|string  true on success, error message on failure.
     */
    public static function validatePassword(string $password): true|string
    {
        if (strlen($password) < 8) {
            return 'Password must be at least 8 characters long.';
        }
        return true;
    }

    /**
     * Validate a Display Name string — the public-facing identity shown
     * wherever a staff account is credited to a visitor, distinct from the
     * private login Username.
     *
     * @return true|string  true on success, error message on failure.
     */
    public static function validateDisplayName(string $displayName): true|string
    {
        if ($displayName === '') {
            return 'Display Name cannot be empty.';
        }
        if (mb_strlen($displayName) > 100) {
            return 'Display Name must be 100 characters or fewer.';
        }
        return true;
    }

    /**
     * Return true when $displayName is identical (case-insensitive) to
     * $username. Used to stop an account from silently defeating the
     * Username/Display Name separation at creation or edit time — a
     * Display Name identical to the login Username still exposes that
     * credential to anywhere the Display Name is shown publicly.
     */
    public static function usernameMatchesDisplayName(string $username, string $displayName): bool
    {
        return mb_strtolower($username) === mb_strtolower($displayName);
    }

    /**
     * Return true when $username is already taken by a different user.
     */
    public static function usernameExists(string $username, int $exclude_id = 0): bool
    {
        return LumoraDB::fetchOne(
            'SELECT id FROM `{PREFIX}users` WHERE username = ? AND id != ?',
            [$username, $exclude_id]
        ) !== null;
    }

    /**
     * Return true when $email is already in use by a different user.
     * An empty email is never considered a duplicate.
     */
    public static function emailExists(string $email, int $exclude_id = 0): bool
    {
        if ($email === '') {
            return false;
        }
        return LumoraDB::fetchOne(
            "SELECT id FROM `{PREFIX}users` WHERE email = ? AND email != '' AND id != ?",
            [$email, $exclude_id]
        ) !== null;
    }

    // ── Read queries ──────────────────────────────────────────────────────────

    /**
     * Accounts eligible as a password-recovery target: every user belonging
     * to a group (role) that holds both 'user_management' and
     * 'site_configuration' — i.e. an account that can actually reach
     * Users/Groups and Configuration once logged back in — rather than
     * literally `role = 'admin'`. Groups are dynamic as of Migration0007, so
     * an administrator's account may have been moved to a custom group with
     * equivalent permissions; matching by permission keeps recovery working
     * in that case. Oldest account first. Used by admin/forgot_password.php
     * (mails/writes a reset link to the single oldest match) and
     * reset-password.php (the unauthenticated emergency reset, which lists
     * every match for the admin to choose from).
     *
     * @return list<array{id: int, username: string, email: string}>
     */
    public static function getRecoveryAccounts(): array
    {
        $recovery_roles = [];
        foreach (GroupService::getAllGroups() as $g) {
            if (in_array('user_management', $g['permissions'], true)
                && in_array('site_configuration', $g['permissions'], true)
            ) {
                $recovery_roles[] = $g['slug'];
            }
        }

        if ($recovery_roles === []) {
            return [];
        }

        $ph = implode(',', array_fill(0, count($recovery_roles), '?'));
        return LumoraDB::fetchAll(
            "SELECT id, username, email FROM `{PREFIX}users` WHERE role IN ({$ph}) ORDER BY id ASC",
            $recovery_roles
        );
    }

    /**
     * Count all user accounts.
     */
    public static function countUsers(): int
    {
        return (int) LumoraDB::fetchValue('SELECT COUNT(*) FROM `{PREFIX}users`');
    }

    /**
     * Fetch a paginated list of users, sorted by role priority then username.
     * Requires Migration0003 (is_active column must exist).
     *
     * @return list<array{id: int, username: string, display_name: string, email: string,
     *                     role: string, is_active: int, last_login: string|null, created_at: string}>
     */
    public static function getPaginatedUsers(int $page, int $per_page): array
    {
        $page     = max(1, $page);
        $per_page = max(1, $per_page);
        $offset   = ($page - 1) * $per_page;

        // Custom (non-system) roles have no entry in the FIELD() list and so
        // evaluate to 0; the leading boolean term pushes them after the three
        // system roles instead of before, since ORDER BY otherwise sorts
        // unmatched rows first.
        return LumoraDB::fetchAll(
            "SELECT id, username, display_name, email, role, is_active, last_login, created_at
               FROM `{PREFIX}users`
              ORDER BY (FIELD(role, 'admin', 'moderator', 'contributor') = 0),
                       FIELD(role, 'admin', 'moderator', 'contributor'), username ASC
              LIMIT ? OFFSET ?",
            [$per_page, $offset]
        );
    }

    /**
     * Fetch a single user row by ID.
     * Returns null when not found.
     *
     * @return array{id: int, username: string, display_name: string, email: string, role: string,
     *               is_active: int, last_login: string|null, created_at: string}|null
     */
    public static function getUser(int $id): ?array
    {
        $row = LumoraDB::fetchOne(
            'SELECT id, username, display_name, email, role, is_active, last_login, created_at
               FROM `{PREFIX}users`
              WHERE id = ?',
            [$id]
        );
        return $row ?: null;
    }

    // ── Write operations ──────────────────────────────────────────────────────

    /**
     * Create a new user account.
     *
     * @return int|string  New user ID on success, error message string on failure.
     */
    public static function createUser(
        string $username,
        string $password,
        string $email,
        string $role,
        string $displayName
    ): int|string {
        $v = self::validateUsername($username);
        if ($v !== true) return $v;

        $v = self::validateDisplayName($displayName);
        if ($v !== true) return $v;

        $v = self::validatePassword($password);
        if ($v !== true) return $v;

        if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return 'Invalid email address format.';
        }

        if (!GroupService::groupExists($role)) {
            return 'Invalid role selected.';
        }

        if ($role !== self::LOWEST_PRIVILEGE_ROLE
            && self::usernameMatchesDisplayName($username, $displayName)
        ) {
            return 'Display Name cannot be the same as Username for this role.';
        }

        if (self::usernameExists($username)) {
            return 'That username is already taken.';
        }

        if (self::emailExists($email)) {
            return 'That email address is already in use by another account.';
        }

        $id = LumoraDB::insert('users', [
            'username'      => $username,
            'display_name'  => $displayName,
            'password_hash' => password_hash($password, PASSWORD_BCRYPT, ['cost' => 12]),
            'email'         => $email,
            'role'          => $role,
            'is_active'     => 1,
        ]);

        return (int) $id;
    }

    /**
     * Update a user's profile (username, display name, email, and/or role).
     * Password changes must be made via resetPassword().
     *
     * @param array{username?: string, display_name?: string, email?: string, role?: string} $data
     * @return true|string  true on success, error message on failure.
     */
    public static function updateUser(int $id, array $data): true|string
    {
        $user = self::getUser($id);
        if (!$user) {
            return 'User not found.';
        }

        $updates = [];

        if (isset($data['username'])) {
            $username = trim($data['username']);
            $v = self::validateUsername($username);
            if ($v !== true) return $v;
            if (self::usernameExists($username, $id)) return 'That username is already taken.';
            $updates['username'] = $username;
        }

        if (isset($data['display_name'])) {
            $displayName = trim($data['display_name']);
            $v = self::validateDisplayName($displayName);
            if ($v !== true) return $v;
            $updates['display_name'] = $displayName;
        }

        if (array_key_exists('email', $data)) {
            $email = trim($data['email']);
            if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
                return 'Invalid email address format.';
            }
            if (self::emailExists($email, $id)) {
                return 'That email address is already in use by another account.';
            }
            $updates['email'] = $email;
        }

        if (isset($data['role'])) {
            if (!GroupService::groupExists($data['role'])) {
                return 'Invalid role selected.';
            }
            $updates['role'] = $data['role'];
        }

        // Re-check the guard against the effective post-update values, since
        // username/display_name/role can each be changed independently (or
        // not at all) in a single call.
        $effectiveRole        = $updates['role']         ?? $user['role'];
        $effectiveUsername    = $updates['username']     ?? $user['username'];
        $effectiveDisplayName = $updates['display_name'] ?? $user['display_name'];
        if ($effectiveRole !== self::LOWEST_PRIVILEGE_ROLE
            && self::usernameMatchesDisplayName($effectiveUsername, $effectiveDisplayName)
        ) {
            return 'Display Name cannot be the same as Username for this role.';
        }

        if (!empty($updates)) {
            LumoraDB::update('users', $updates, 'id = ?', [$id]);
        }

        return true;
    }

    /**
     * Enable or disable a user account.
     *
     * Guards:
     *   - Cannot deactivate the last active administrator account.
     *
     * @return true|string  true on success, error message on failure.
     */
    public static function setActive(int $id, bool $active, int $current_user_id): true|string
    {
        $user = self::getUser($id);
        if (!$user) {
            return 'User not found.';
        }

        // Guard: cannot deactivate the last active administrator.
        if (!$active && $user['role'] === 'admin') {
            $other_active_admins = (int) LumoraDB::fetchValue(
                "SELECT COUNT(*) FROM `{PREFIX}users`
                  WHERE role = 'admin' AND is_active = 1 AND id != ?",
                [$id]
            );
            if ($other_active_admins === 0) {
                return 'Cannot deactivate the last active administrator account.';
            }
        }

        LumoraDB::update('users', ['is_active' => $active ? 1 : 0], 'id = ?', [$id]);
        return true;
    }

    /**
     * Permanently delete a user account.
     *
     * Guards:
     *   - Cannot delete your own account.
     *   - Cannot delete the last remaining administrator account.
     *
     * Clears all remember-me and password-reset tokens for the deleted user.
     *
     * @return true|string  true on success, error message on failure.
     */
    public static function deleteUser(int $id, int $current_user_id): true|string
    {
        $user = self::getUser($id);
        if (!$user) {
            return 'User not found.';
        }

        if ($id === $current_user_id) {
            return 'You cannot delete your own account. '
                 . 'Use Account Management to make changes.';
        }

        if ($user['role'] === 'admin') {
            $other_admins = (int) LumoraDB::fetchValue(
                "SELECT COUNT(*) FROM `{PREFIX}users` WHERE role = 'admin' AND id != ?",
                [$id]
            );
            if ($other_admins === 0) {
                return 'Cannot delete the last administrator account.';
            }
        }

        // Revoke persistent tokens and album assignments before deleting the row.
        lumora_clear_remember_tokens($id);
        lumora_clear_reset_tokens($id);
        AlbumAssignmentService::removeAllAssignmentsForUser($id);

        LumoraDB::delete('users', 'id = ?', [$id]);
        return true;
    }

    /**
     * Reset a user's password (admin-initiated; no current-password check).
     *
     * Also revokes all remember-me tokens, forcing a fresh login on all
     * devices after the password is changed.
     *
     * @return true|string  true on success, error message on failure.
     */
    public static function resetPassword(int $id, string $new_password): true|string
    {
        $v = self::validatePassword($new_password);
        if ($v !== true) return $v;

        $affected = LumoraDB::update(
            'users',
            ['password_hash' => password_hash($new_password, PASSWORD_BCRYPT, ['cost' => 12])],
            'id = ?',
            [$id]
        );

        if ($affected === 0) {
            return 'User not found.';
        }

        // Invalidate all remember-me tokens to force a fresh login everywhere.
        lumora_clear_remember_tokens($id);

        return true;
    }

    // ── HTML helpers ──────────────────────────────────────────────────────────

    /**
     * Return an HTML <option> list for a role <select>.
     * The option matching $current is marked selected.
     */
    public static function roleOptions(string $current = ''): string
    {
        $html = '';
        foreach (GroupService::getAllGroups() as $g) {
            $sel   = ($g['slug'] === $current) ? ' selected' : '';
            $html .= '<option value="' . h($g['slug']) . '"' . $sel . '>'
                   . h($g['name']) . '</option>';
        }
        return $html;
    }

    /**
     * Return a Bootstrap 5 badge for the given role (group) slug.
     */
    public static function roleBadge(string $role): string
    {
        $group = GroupService::getGroupBySlug($role);
        $label = $group['name'] ?? (self::ROLE_LABELS[$role] ?? $role);
        $cls   = match ($role) {
            'admin'       => 'bg-danger',
            'moderator'   => 'bg-warning text-dark',
            'contributor' => 'bg-secondary',
            default       => 'bg-info text-dark',
        };
        return '<span class="badge ' . $cls . '">' . h($label) . '</span>';
    }

    /**
     * Domain for the From address of password-reset mail: the configured
     * base URL's host, else the request host, reduced to hostname characters
     * so a forged Host header can never inject extra mail headers.
     *
     * @psalm-taint-specialize
     * @psalm-taint-escape header
     */
    public static function resetMailDomain(string $baseUrl, string $requestHost): string
    {
        $host = parse_url($baseUrl, PHP_URL_HOST);
        $host = is_string($host) && $host !== '' ? $host : $requestHost;
        $host = (string) preg_replace('/[^A-Za-z0-9.\-]/', '', explode(':', $host)[0]);
        return $host !== '' ? $host : 'localhost';
    }
}
