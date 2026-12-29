<?php

declare(strict_types=1);

/*
 * MCP Bundle for Contao Open Source CMS
 * @author     Web Ex Machina
 *
 * @see        https://github.com/Web-Ex-Machina/contao-mcp-bundle/
 * @license    https://www.apache.org/licenses/LICENSE-2.0 Apache 2.0
 */

namespace WebExMachina\McpBundle\Security;

use Contao\CoreBundle\Framework\ContaoFramework;
use Contao\StringUtil;
use Contao\UserModel;
use WebExMachina\McpBundle\Model\McpTokenModel;

class TokenManager
{
    public const PREFIX = 'cmcp_';

    private const string ALPHABET = 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789';

    private const int LENGTH = 40;

    public function __construct(private readonly ContaoFramework $framework)
    {
    }

    /**
     * @param list<string> $scopes
     */
    public function issue(int $userId, string $name, array $scopes, int|null $expiresAt): IssuedToken
    {
        $random = '';

        for ($i = 0; $i < self::LENGTH; ++$i) {
            $random .= self::ALPHABET[random_int(0, \strlen(self::ALPHABET) - 1)];
        }

        $plain = self::PREFIX . $random;

        $model = $this->framework->createInstance(McpTokenModel::class);
        $model->pid = $userId;
        $model->tstamp = time();
        $model->name = $name;
        $model->token_hash = hash('sha256', $plain);
        $model->token_prefix = substr($random, 0, 8);
        $model->scopes = serialize($scopes);
        $model->expires_at = $expiresAt;
        $model->last_used_at = 0;
        $model->save();

        return new IssuedToken($plain, $model);
    }

    /**
     * Returns the token for a plain value, or null if it is unknown, expired, or its
     * user cannot log in.
     */
    public function authenticate(string $plain): McpTokenModel|null
    {
        if (! str_starts_with($plain, self::PREFIX)) {
            return null;
        }

        $hash = hash('sha256', $plain);
        $token = $this->framework->getAdapter(McpTokenModel::class)->findOneBy('token_hash', $hash);

        if (! $token instanceof McpTokenModel || ! hash_equals((string) $token->token_hash, $hash)) {
            return null;
        }

        if ($token->expires_at && (int) $token->expires_at <= time()) {
            return null;
        }

        $user = $this->framework->getAdapter(UserModel::class)->findById((int) $token->pid);

        if (! $user instanceof UserModel || ! $this->canLogin($user)) {
            return null;
        }

        $token->last_used_at = time();
        $token->save();

        return $token;
    }

    public function hasScope(McpTokenModel $token, string $scope): bool
    {
        return \in_array($scope, StringUtil::deserialize($token->scopes, true), true);
    }

    public function revoke(McpTokenModel $token): void
    {
        $token->delete();
    }

    private function canLogin(UserModel $user): bool
    {
        $now = time();

        if ($user->disable) {
            return false;
        }

        if ((string) $user->start !== '' && (int) $user->start > $now) {
            return false;
        }

        return (string) $user->stop === '' || (int) $user->stop > $now;
    }
}
