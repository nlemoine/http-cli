# Changelog

## [1.3.0](https://github.com/nlemoine/http-cli/compare/1.2.0...1.3.0) (2026-12-24)


### Features

* serve static files ([bc2cd33](https://github.com/nlemoine/http-cli/commit/bc2cd333757ab1078feb7e53868c1ad3235940f5))


### Bug Fixes

* accept a header name made of digits ([c087048](https://github.com/nlemoine/http-cli/commit/c087048d5ae6310f5f7c5f94407adddf30dc9129))
* accept a response header name made of digits with Guzzle ([9fe3e34](https://github.com/nlemoine/http-cli/commit/9fe3e342221d0ad68808b7ce6d9bd93f1a3800da))
* accept the files whose path has a short name on Windows ([2e04f49](https://github.com/nlemoine/http-cli/commit/2e04f495d00fb678218b0e8afda8229d0cdb09bb))
* add toStream() to the responses of the Symfony client ([6a8fa06](https://github.com/nlemoine/http-cli/commit/6a8fa06491be2fc9c56ae22ac619b2b49b32df3f))
* don't give the Proxy header to the script as HTTP_PROXY ([6340074](https://github.com/nlemoine/http-cli/commit/6340074cb074cd0c18d0f8a9d3a571a6696ad3b0))
* don't give the request of the caller to the script ([15a33be](https://github.com/nlemoine/http-cli/commit/15a33beef5fa1220de90166e04c091d93a255ce9))
* fill $_COOKIE from the Cookie header ([d2ca5d3](https://github.com/nlemoine/http-cli/commit/d2ca5d3f66a00ab00dc91041b0df49ebf074af9a))
* fill $_POST from a form given as a body ([6677f3b](https://github.com/nlemoine/http-cli/commit/6677f3bb3781ee643399d4f9eb4da5e6d671c3de))
* give the credentials of the request to the script ([030df98](https://github.com/nlemoine/http-cli/commit/030df98e16eb46d5036b9bb8ad40bdbe2bfe0b0a))
* give the target of a redirect in the Symfony client ([77586ca](https://github.com/nlemoine/http-cli/commit/77586ca4e7b45b6df7118523526880d25cfde458))
* ignore an unknown Symfony option given as null ([341501e](https://github.com/nlemoine/http-cli/commit/341501ec4be118851f27e5ebca15ebd18319fa89))
* remove a deprecation of the Guzzle adapter on PHP 8.5 ([fbc984b](https://github.com/nlemoine/http-cli/commit/fbc984bc83c6fba946ddff1d389d4bea029cff9f))
* resolve paths without PHP's realpath cache ([1b8a6d9](https://github.com/nlemoine/http-cli/commit/1b8a6d921add0cb3fcc5c7395c543c3b299c1709))
* return a 500 when the script ends with a fatal error ([39b0139](https://github.com/nlemoine/http-cli/commit/39b01399eea5f33cf079f7e2202bcc17a4140eee))
* return user_data from the Symfony response ([d07d3f8](https://github.com/nlemoine/http-cli/commit/d07d3f879259f4dd4acd3bb82c51ec1b5b79bf26))
* run a script in its own directory ([85597c5](https://github.com/nlemoine/http-cli/commit/85597c5b27946f9fd650b1a122d58369a2e217f6))
* run the index.php of a directory ([a1be95c](https://github.com/nlemoine/http-cli/commit/a1be95ca3c868ddfde1b99400eec9325ce2a6d00))
* send the cookies of setcookie() and setrawcookie() ([bdc0278](https://github.com/nlemoine/http-cli/commit/bdc02780ab9ca09e4cea6093f6caa9309617faf0))
* send the default Content-Type of PHP ([9330289](https://github.com/nlemoine/http-cli/commit/9330289b6af1d1cce2fdbd4e2ce1670f78f218c5))
* send the session cookie and the cache headers as PHP does ([59e46ec](https://github.com/nlemoine/http-cli/commit/59e46ecc45751672b57c34621ea2589e4d48a6e3))
* stream every response whatever the keys in the Symfony client ([cccbb1d](https://github.com/nlemoine/http-cli/commit/cccbb1dfe81a41849f47f8bcc12d9cb411556022))
* stream the responses of the Symfony client in several chunks ([8f93b80](https://github.com/nlemoine/http-cli/commit/8f93b801877da0381cd4b23cc86b8626889ee1eb))
* take the shutdown functions and destructors into account ([4fc4b5a](https://github.com/nlemoine/http-cli/commit/4fc4b5aa240a4e95cc7d3d8db21ed40c1935a02f))

## [1.2.0](https://github.com/nlemoine/http-cli/compare/1.1.2...1.2.0) (2026-11-26)


### Features

* support Guzzle 8 ([#10](https://github.com/nlemoine/http-cli/issues/10)) ([a59256a](https://github.com/nlemoine/http-cli/commit/a59256a3dd18426518a4a26fd22334ba53e89925))


### Bug Fixes

* accept a float delay in the Guzzle handler ([4bbd65c](https://github.com/nlemoine/http-cli/commit/4bbd65cc2bdda19300fd38d27d4aa5c775d7b047))
* accept the options a Guzzle client passes to the handler ([5dbf01c](https://github.com/nlemoine/http-cli/commit/5dbf01c43dea3f2a8e601bbabe9562e39fb5a537))
* align the Guzzle handler with Guzzle 8 on three edge cases ([0ddadb6](https://github.com/nlemoine/http-cli/commit/0ddadb6e01acd751fc4c3ad28d9016dbd13a8a83))
* build $_REQUEST in the script's PHP process, as PHP does ([45c7441](https://github.com/nlemoine/http-cli/commit/45c74419ba3fe9423c5d595facadf6fcd2f3c369))
* follow PHP when request_order is set but empty ([e5982db](https://github.com/nlemoine/http-cli/commit/e5982dbf1673e1f76a3326ac5aaa54fb8252ccea))
* implement the session ID interfaces for PHP 8.6 ([35a99a8](https://github.com/nlemoine/http-cli/commit/35a99a896af118d8a65568c06772be3af8c350cf))
* keep the whole decoded body when the response is gzipped ([6055480](https://github.com/nlemoine/http-cli/commit/6055480e3354a3c4dcc96ab764298a564f6c19c9))
* make multipart file uploads work ([2cde307](https://github.com/nlemoine/http-cli/commit/2cde3078f9c7e0a74b3713781f24351972823cee))
* reject with a Guzzle transfer failure as is ([38c1dca](https://github.com/nlemoine/http-cli/commit/38c1dcad0c50b561d370ce3f5e60a2bfe8223f47))
* set the superglobals by name so $_ENV reaches the script ([fbabd0f](https://github.com/nlemoine/http-cli/commit/fbabd0ff1c4ce7881f2de9fe9254482358bcb638))


### Miscellaneous Chores

* add GitHub Sponsors to composer funding ([efc49af](https://github.com/nlemoine/http-cli/commit/efc49af317476e9a15f9300e6a724c3659252ba0))
* Add README badges ([05bc01b](https://github.com/nlemoine/http-cli/commit/05bc01b978418b7aba526424b6b283fba80b16ef))
* update PHP QA workflow reference to latest commit ([f32388c](https://github.com/nlemoine/http-cli/commit/f32388c189075170edd1424f51910031903e4633))
* update PHP QA workflow reference to latest version ([9766f77](https://github.com/nlemoine/http-cli/commit/9766f77f4349e0f807746bc7e8468d2cdb5fb832))
* validate phpunit.xml.dist against the installed PHPUnit schema ([7907d3a](https://github.com/nlemoine/http-cli/commit/7907d3a202af6f66683e08c035b5e2f51063d34a))

## [1.1.2](https://github.com/nlemoine/http-cli/compare/1.1.1...1.1.2) (2026-11-06)


### Bug Fixes

* confine the executed script to the document root ([4eb3d75](https://github.com/nlemoine/http-cli/commit/4eb3d756ea1c7435abf1757154d6637342bc7b7e))
* read the response metadata from a file instead of the output ([0635f51](https://github.com/nlemoine/http-cli/commit/0635f514caf4c0f81e7e612d90d57829388e9594))
* remove upload temporary files when the request is over ([a499fe7](https://github.com/nlemoine/http-cli/commit/a499fe7a13aace69fe5556894602816fb4546aaf))
* return a 500 when the script doesn't hand back its response metadata ([05ab319](https://github.com/nlemoine/http-cli/commit/05ab319d189f4f829f12e877508fee6691f6ef61))
* stop InheritEnvGlobalsHandler from passing request variables to the script ([9bc786b](https://github.com/nlemoine/http-cli/commit/9bc786bf73c4096f1487cb10deae950a1a5715df))
* stop passing the calling process's request body to the script ([40f7838](https://github.com/nlemoine/http-cli/commit/40f78384ce7e065610fd456bc225f45c15e29671))


### Miscellaneous Chores

* add support links to composer.json ([5b88d44](https://github.com/nlemoine/http-cli/commit/5b88d44b4a2d44fab4b94d087bd9f43c417612f7))
* apply the Rector and ECS fixes ([e10cbe1](https://github.com/nlemoine/http-cli/commit/e10cbe197c46c865162ee9c6d3f6fc78160ab155))
* drop the v from GitHub release names ([5b6b08d](https://github.com/nlemoine/http-cli/commit/5b6b08d2e0695b44ddb1120699e582bfc25f34f7))
* fix export-ignore rules in .gitattributes ([b7e101e](https://github.com/nlemoine/http-cli/commit/b7e101e53471783d42f5b6b7922fdcfe36dcc671))

## [1.1.1](https://github.com/nlemoine/http-cli/compare/1.1.0...1.1.1) (2026-06-16)


### Bug Fixes

* ignore Symfony HTTP Client 8.1 max_connect_duration option ([23bdd22](https://github.com/nlemoine/http-cli/commit/23bdd22a2efb0e82d2e44fccf6d692405215fc54))
* throw a clear error when no executable file can be resolved ([80fc09a](https://github.com/nlemoine/http-cli/commit/80fc09ae06927ce7d140634a25031ac10af65795))

## [1.1.0](https://github.com/nlemoine/http-cli/compare/1.0.0...1.1.0) (2026-04-02)


### Features

* implement GlobalsHandler interface and InheritEnvGlobalsHandler for environment variable management ([af57507](https://github.com/nlemoine/http-cli/commit/af57507c48cdc6d63b5dd469ea28ae98fbb1c12f))

## 1.0.0 (2026-01-02)


### Features

* Release `n5s/http-cli` ([f2a1014](https://github.com/nlemoine/http-cli/commit/f2a1014d3931b552397505673e96cd7a300024cf))


### Miscellaneous Chores

* Initial commit ([fbebfe2](https://github.com/nlemoine/http-cli/commit/fbebfe2097dab84de262aa0e8c0c78d43704228a))
