# Upgrade from 1.x to 2.0

## PHP version

PHP 8.3 or newer is required.

## Classes are grouped by role

`n5s\HttpCli\Client` doesn't move. Update the imports of the classes that did.

| 1.x | 2.0 |
| --- | --- |
| `n5s\HttpCli\RequestOptions` | `n5s\HttpCli\Request\RequestOptions` |
| `n5s\HttpCli\RequestOptionsBuilder` | `n5s\HttpCli\Request\RequestOptionsBuilder` |
| `n5s\HttpCli\Response` | `n5s\HttpCli\Response\Response` |
| `n5s\HttpCli\StaticFiles` | `n5s\HttpCli\DocumentRoot\StaticFiles` |
| `n5s\HttpCli\Guzzle\CliHandler` | `n5s\HttpCli\Bridge\Guzzle\CliHandler` |
| `n5s\HttpCli\Symfony\CliClient` | `n5s\HttpCli\Bridge\Symfony\CliClient` |
| `n5s\HttpCli\Symfony\CliResponse` | `n5s\HttpCli\Bridge\Symfony\CliResponse` |
| `n5s\HttpCli\WordPress\Cli` | `n5s\HttpCli\Bridge\WordPress\Cli` |
| `n5s\HttpCli\Guzzle\GuzzleToRequestOptionsAdapter` | `n5s\HttpCli\Bridge\Guzzle\GuzzleToRequestOptionsAdapter` |
| `n5s\HttpCli\Symfony\SymfonyToRequestOptionsAdapter` | `n5s\HttpCli\Bridge\Symfony\SymfonyToRequestOptionsAdapter` |
| `n5s\HttpCli\WordPress\WordPressToRequestOptionsAdapter` | `n5s\HttpCli\Bridge\WordPress\WordPressToRequestOptionsAdapter` |
