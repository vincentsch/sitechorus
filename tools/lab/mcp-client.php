<?php
/**
 * An agent's MCP client talking to WordPress's MCP adapter over STDIO, as an
 * AI tool does. Run by tools/abilities-e2e.sh.
 *
 * Usage: php tools/lab/mcp-client.php <command that starts the adapter's server…>
 *
 * The client starts the server, speaks newline-delimited JSON-RPC to it and
 * goes through a short scenario with the adapter's default server, which
 * reaches every public ability through its discover, get-info and execute
 * tools: the SiteChorus abilities are listed with their descriptions, the
 * site's status and coverage answer, WordPress AI estimates a run, a start
 * of that paid run without the estimate's ID is refused with the next step
 * in the answer, and a dry run that adds a language adds nothing.
 *
 * @package SiteChorus\Tools
 */

declare(strict_types=1);

$command = array_slice( $argv, 1 );

if ( array() === $command ) {
	fwrite( STDERR, "Usage: php tools/lab/mcp-client.php <command that starts the server>\n" );
	exit( 1 );
}

/**
 * One server process and its JSON-RPC conversation.
 */
final class SiteChorusLabMcp {

	/**
	 * Seconds to wait for an answer.
	 */
	private const TIMEOUT = 120;

	/**
	 * The server process.
	 *
	 * @var resource
	 */
	private $process;

	/**
	 * Its standard input and output.
	 *
	 * @var array<int,resource>
	 */
	private array $pipes;

	/**
	 * The next request ID.
	 *
	 * @var int
	 */
	private int $id = 0;

	/**
	 * Start the server.
	 *
	 * @param string[] $command Command and arguments.
	 */
	public function __construct( array $command ) {
		$process = proc_open(
			$command,
			array(
				0 => array( 'pipe', 'r' ),
				1 => array( 'pipe', 'w' ),
				2 => STDERR,
			),
			$pipes
		);

		if ( ! is_resource( $process ) ) {
			throw new RuntimeException( 'The MCP server did not start.' );
		}

		$this->process = $process;
		$this->pipes   = $pipes;
	}

	/**
	 * Send a request and wait for its answer.
	 *
	 * @param string              $method Method.
	 * @param array<string,mixed> $params Parameters.
	 * @return array<string,mixed> The whole answer.
	 */
	public function request( string $method, array $params = array() ): array {
		$id = ++$this->id;
		$this->send(
			array(
				'jsonrpc' => '2.0',
				'id'      => $id,
				'method'  => $method,
				'params'  => (object) $params,
			)
		);

		$deadline = time() + self::TIMEOUT;

		while ( time() < $deadline ) {
			$read   = array( $this->pipes[1] );
			$write  = null;
			$except = null;

			if ( 0 === stream_select( $read, $write, $except, 1 ) ) {
				continue;
			}

			$line = fgets( $this->pipes[1] );

			if ( false === $line ) {
				throw new RuntimeException( "The MCP server stopped before it answered {$method}." );
			}

			$answer = json_decode( $line, true );

			// Only answers to this request count; anything else on the stream is not for it.
			if ( is_array( $answer ) && ( $answer['id'] ?? null ) === $id ) {
				return $answer;
			}
		}//end while

		throw new RuntimeException( "The MCP server did not answer {$method} within " . self::TIMEOUT . ' seconds.' );
	}

	/**
	 * Send a notification, which has no answer.
	 *
	 * @param string $method Method.
	 */
	public function notify( string $method ): void {
		$this->send(
			array(
				'jsonrpc' => '2.0',
				'method'  => $method,
			)
		);
	}

	/**
	 * Call a tool.
	 *
	 * @param string              $name      Tool.
	 * @param array<string,mixed> $arguments Arguments.
	 * @return array<string,mixed> The tool's result.
	 */
	public function call( string $name, array $arguments ): array {
		$answer = $this->request(
			'tools/call',
			array(
				'name'      => $name,
				'arguments' => (object) $arguments,
			)
		);

		if ( ! isset( $answer['result'] ) || ! is_array( $answer['result'] ) ) {
			throw new RuntimeException( "The tool {$name} failed: " . json_encode( $answer ) );
		}

		return $answer['result'];
	}

	/**
	 * End the session: the server stops at the end of its input.
	 *
	 * @return int The server's exit code.
	 */
	public function close(): int {
		fclose( $this->pipes[0] );
		stream_get_contents( $this->pipes[1] );
		fclose( $this->pipes[1] );

		return proc_close( $this->process );
	}

	/**
	 * Write one message line.
	 *
	 * @param array<string,mixed> $message Message.
	 */
	private function send( array $message ): void {
		fwrite( $this->pipes[0], json_encode( $message, JSON_UNESCAPED_SLASHES ) . "\n" );
		fflush( $this->pipes[0] );
	}
}

$step  = 0;
$check = static function ( bool $condition, string $what, mixed $context = null ) use ( &$step ): void {
	++$step;

	if ( ! $condition ) {
		fwrite( STDERR, "Failed: {$what}\n" . ( null === $context ? '' : json_encode( $context, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) . "\n" ) );
		exit( 1 );
	}
};

$mcp = new SiteChorusLabMcp( $command );

$started = $mcp->request(
	'initialize',
	array(
		'protocolVersion' => '2025-11-25',
		'capabilities'    => (object) array(),
		'clientInfo'      => array(
			'name'    => 'sitechorus-abilities-e2e',
			'version' => '1.0.0',
		),
	)
);
$check( isset( $started['result']['protocolVersion'] ), 'The adapter accepts the session.', $started );
$mcp->notify( 'notifications/initialized' );

// The default server's three tools, whatever their exact MCP names.
$tools = array();
foreach ( $mcp->request( 'tools/list' )['result']['tools'] ?? array() as $tool ) {
	foreach ( array( 'discover-abilities', 'get-ability-info', 'execute-ability' ) as $suffix ) {
		if ( str_ends_with( (string) $tool['name'], $suffix ) ) {
			$tools[ $suffix ] = (string) $tool['name'];
		}
	}
}
$check( 3 === count( $tools ), 'The default server offers its discover, get-info and execute tools.', $tools );

// Execute an ability; the answer, or the error text an agent sees.
$execute = static function ( string $ability, array $parameters = array() ) use ( $mcp, $tools ): array {
	$result = $mcp->call(
		$tools['execute-ability'],
		array(
			'ability_name' => $ability,
			'parameters'   => (object) $parameters,
		)
	);

	if ( true === ( $result['isError'] ?? false ) ) {
		return array( 'error' => (string) ( $result['content'][0]['text'] ?? '' ) );
	}

	$data = $result['structuredContent']['data'] ?? null;

	return array( 'data' => is_array( $data ) ? $data : array() );
};

// 1. The SiteChorus abilities are listed with their descriptions.
$listed = $mcp->call( $tools['discover-abilities'], array() );
$found  = array();
foreach ( $listed['structuredContent']['abilities'] ?? array() as $ability ) {
	if ( str_starts_with( (string) ( $ability['name'] ?? '' ), 'sitechorus/' ) ) {
		$found[ $ability['name'] ] = (string) ( $ability['description'] ?? '' );
	}
}
$check( 21 === count( $found ), 'All 21 SiteChorus abilities are listed.', array_keys( $found ) );
$check( array() === array_filter( $found, static fn ( string $description ): bool => '' === $description ), 'Every ability has a description.', $found );
$check( str_starts_with( $found['sitechorus/get-status'] ?? '', 'Where the site stands:' ), 'sitechorus/get-status says what it answers.', $found );

$info = $mcp->call( $tools['get-ability-info'], array( 'ability_name' => 'sitechorus/create-job' ) );
$check( isset( $info['structuredContent']['input_schema']['properties']['confirm_estimate'] ), 'The input schema of sitechorus/create-job names confirm_estimate.', $info );

// 2. The site's status and coverage.
$site_status = $execute( 'sitechorus/get-status' );
$check( isset( $site_status['data'] ) && array() !== $site_status['data'], 'sitechorus/get-status answers without input.', $site_status );

$coverage = $execute( 'sitechorus/get-coverage' );
$check( isset( $coverage['data'] ) && array() !== $coverage['data'], 'sitechorus/get-coverage answers.', $coverage );

// 3. WordPress AI, backed by the lab's fake AI client, estimates a run.
$run      = array(
	'selection' => array( 'all' => true ),
	'editions'  => array( 'de' ),
	'source'    => 'wordpress-ai',
);
$estimate = $execute( 'sitechorus/estimate-job', $run );
$check( isset( $estimate['data']['id'] ) && is_string( $estimate['data']['id'] ) && '' !== $estimate['data']['id'], 'sitechorus/estimate-job answers an estimate with its ID.', $estimate );
$check( true === ( $estimate['data']['paid'] ?? null ) && ( $estimate['data']['words'] ?? 0 ) > 0, 'The estimate counts the words of a paid source.', $estimate );

// 4. Starting that paid run without the estimate's ID is refused, with the next step in the answer.
$refused = $execute( 'sitechorus/create-job', $run );
$check( isset( $refused['error'] ), 'sitechorus/create-job without confirm_estimate is refused.', $refused );
$check( str_starts_with( $refused['error'] ?? '', 'WordPress AI costs money, so sitechorus/create-job needs confirm_estimate. Nothing was started.' ), 'The refusal says why.', $refused );
$check( str_contains( $refused['error'] ?? '', 'Call sitechorus/estimate-job with the same arguments and show the estimate to the person.' ), 'The agent sees the next step.', $refused );

// 5. A dry run that adds a language answers a preview and adds nothing.
$language = array(
	'id'       => 'it',
	'language' => 'it',
	'locale'   => 'it_IT',
	'name'     => 'Italian',
	'dry_run'  => true,
);
$dry_run  = $execute( 'sitechorus/create-edition', $language );
$check( true === ( $dry_run['data']['dry_run'] ?? null ) && array() !== ( $dry_run['data']['summary'] ?? array() ), 'sitechorus/create-edition with dry_run answers a preview.', $dry_run );

$editions = $execute( 'sitechorus/list-editions' );
$check( isset( $editions['data']['items'] ) && ! in_array( 'it', array_column( $editions['data']['items'], 'id' ), true ), 'The dry run added no language.', $editions );

$exit = $mcp->close();
$check( 0 === $exit, 'The MCP server ends with its input.', $exit );

fwrite( STDOUT, "Abilities end to end: {$step} checks passed.\n" );
