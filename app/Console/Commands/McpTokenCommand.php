<?php

namespace App\Console\Commands;

use App\Http\Controllers\McpController;
use App\Models\User;
use Illuminate\Console\Command;

/**
 * Make or remove the sign-in token an AI app uses for the MCP endpoint.
 * The token can only read data, and only what the user's POS role allows.
 */
class McpTokenCommand extends Command
{
    protected $signature = 'mcp:token
        {email : POS login email of the user the AI app will act as}
        {--name=AI app : A label for this token, such as "Claude on KV laptop"}
        {--days=90 : Days until the token stops working (0 = never)}
        {--list : List this user\'s MCP tokens instead of making one}
        {--revoke= : Remove the MCP token with this id, or "all"}';

    protected $description = 'Make, list or remove read-only MCP tokens for AI apps';

    public function handle(): int
    {
        $user = User::whereRaw('lower(email) = ?', [strtolower($this->argument('email'))])->first();
        if (! $user) {
            $this->error('No user with that email.');

            return self::FAILURE;
        }

        $tokens = $user->tokens()->where('abilities', 'like', '%'.McpController::ABILITY.'%');

        if ($this->option('list')) {
            $this->table(['id', 'name', 'last used', 'expires'], $tokens->get()->map(fn ($t) => [
                $t->id, $t->name, $t->last_used_at ?? 'never', $t->expires_at ?? 'never',
            ]));

            return self::SUCCESS;
        }

        if ($revoke = $this->option('revoke')) {
            $count = $revoke === 'all' ? $tokens->delete() : $tokens->whereKey($revoke)->delete();
            $this->info("Removed $count MCP token(s).");

            return self::SUCCESS;
        }

        $days = (int) $this->option('days');
        $token = $user->createToken(
            'mcp: '.$this->option('name'),
            [McpController::ABILITY],
            $days > 0 ? now()->addDays($days) : null
        );

        $this->info('MCP token made. Copy it now; it is not shown again.');
        $this->line('');
        $this->line('  URL:   '.rtrim(config('app.url'), '/').'/api/mcp');
        $this->line('  Token: '.$token->plainTextToken);
        $this->line('');
        $this->line('Send it as the header  Authorization: Bearer <token>');
        $this->line('Token id '.$token->accessToken->id.($days > 0 ? ", expires in $days days." : ', never expires.'));

        return self::SUCCESS;
    }
}
