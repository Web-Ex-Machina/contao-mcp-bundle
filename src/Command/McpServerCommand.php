<?php

declare(strict_types=1);

/*
 * MCP Bundle for Contao Open Source CMS
 * @author     Web Ex Machina
 *
 * @see        https://github.com/Web-Ex-Machina/contao-mcp-bundle/
 * @license    https://www.apache.org/licenses/LICENSE-2.0 Apache 2.0
 */

namespace WebExMachina\McpBundle\Command;

use Contao\BackendUser;
use Contao\CoreBundle\Framework\ContaoFramework;
use Mcp\Server\Transport\StdioTransport;
use Mcp\Server\Transport\TransportInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use WebExMachina\McpBundle\Mcp\ServerFactory;
use WebExMachina\McpBundle\Model\McpTokenModel;
use WebExMachina\McpBundle\Security\TokenManager;
use WebExMachina\McpBundle\Security\UserContext;

#[AsCommand(name: 'contao:mcp:server', description: 'Runs the MCP server over stdio, for an AI on this machine.')]
class McpServerCommand extends Command
{
    public const ENV_TOKEN = 'CONTAO_MCP_TOKEN';

    public function __construct(
        private readonly ContaoFramework $framework,
        private readonly TokenManager $tokenManager,
        private readonly UserContext $userContext,
        private readonly ServerFactory $serverFactory,
        private readonly RequestStack $requestStack,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('token', null, InputOption::VALUE_REQUIRED, 'MCP token (default: the ' . self::ENV_TOKEN . ' environment variable)');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $this->framework->initialize();

        $plain = (string) ($input->getOption('token') ?: getenv(self::ENV_TOKEN));
        $token = $plain === '' ? null : $this->tokenManager->authenticate($plain);

        // Logs the token's user in; refused when the user lost the "Use MCP" right
        if (! $token instanceof McpTokenModel || ! $this->userContext->login($token) instanceof BackendUser) {
            // stdout belongs to the protocol: errors go to stderr
            $error = $output instanceof ConsoleOutputInterface ? $output->getErrorOutput() : $output;
            $error->writeln('<error>Invalid or missing MCP token.</error>');

            return Command::FAILURE;
        }

        // A back office request, as for the /mcp route: Contao's version history (and
        // other code run on approval) reads the current request
        $request = Request::create('/contao/mcp');
        $request->attributes->set('_scope', 'backend');
        $this->requestStack->push($request);

        return (int) $this->serverFactory->create($token)->build()->run($this->createTransport());
    }

    /**
     * @return TransportInterface<int>
     */
    protected function createTransport(): TransportInterface
    {
        return new StdioTransport();
    }
}
