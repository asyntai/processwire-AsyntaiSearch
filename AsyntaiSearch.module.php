<?php namespace ProcessWire;

/**
 * Asyntai AI Search for ProcessWire.
 *
 * Everything this module remembers, the calls it makes to Asyntai, and the
 * script it puts on the public site. The admin screen lives in
 * ProcessAsyntaiSearch, in this same directory, and reads this class.
 *
 * State lives in its own table rather than in module config, for one reason:
 * the preview secret must never be printed into a form in the browser, and
 * module config exists to be shown in one. The site id and the cached status
 * change without anybody opening a screen, so they live in the table too.
 *
 * @copyright Asyntai
 * @license MIT
 */
class AsyntaiSearch extends WireData implements Module {

	const TABLE = 'asyntai_search';

	public static function getModuleInfo() {
		return array(
			'title' => 'Asyntai AI Search',
			'version' => '1.0.0',
			'summary' => 'An AI search bar for your site. Visitors describe what they want, in their own words, and it finds the page.',
			'author' => 'Asyntai',
			'href' => 'https://asyntai.com/documentation/processwire-ai-search/',
			'icon' => 'search',
			'singular' => true,
			'autoload' => true,
			'requires' => array('ProcessWire>=3.0.165', 'PHP>=7.2'),
			'installs' => array('ProcessAsyntaiSearch'),
		);
	}

	/**
	 * Where this site's PHP talks to Asyntai.
	 *
	 * Overridable from site/config.php so a staging copy can point at a test
	 * server. There is deliberately no field for it: a settings screen that
	 * lets somebody retype the server address is a settings screen that lets
	 * somebody break their own site in a way support cannot see.
	 *
	 * @return string
	 */
	public function origin() {
		$origin = $this->wire('config')->asyntaiSearchOrigin;
		return $origin ? rtrim($origin, '/') : 'https://asyntai.com';
	}

	/**
	 * What the VISITOR'S browser downloads, which is not the same host as the
	 * one above. Every other install route we document points at the widget
	 * subdomain, so this one does too.
	 *
	 * @return string
	 */
	public function scriptUrl() {
		$url = $this->wire('config')->asyntaiSearchScript;
		return $url ? $url : 'https://widget.asyntai.com/static/js/search-widget.js';
	}

	// -----------------------------------------------------------------
	// Public site
	// -----------------------------------------------------------------

	public function ready() {
		$page = $this->wire('page');
		if(!$page || !$page->id) return;
		if($page->template && $page->template->name === 'admin') return;
		$this->addHookAfter('Page::render', $this, 'hookPageRender');
		$this->addHookAfter('ProcessWire::finished', $this, 'hookFinished');
	}

	/**
	 * Put the widget script in the head of every public page.
	 *
	 * In the head rather than after the load event, unlike our chat widget:
	 * this bar sits in the header, and a late swap means the visitor watches
	 * the site's search box get replaced in front of them.
	 *
	 * @param HookEvent $event
	 */
	public function hookPageRender(HookEvent $event) {
		$page = $event->object;
		if(!$page instanceof Page) return;
		if($page->template && $page->template->name === 'admin') return;
		if(self::isProbeRequest()) return;

		$html = $event->return;
		if(!is_string($html) || stripos($html, '</head>') === false) return;
		// A page rendered inside another page (a teaser, a sitemap) passes
		// through here too, and one script per document is enough.
		if(strpos($html, 'data-asyntai-id=') !== false) return;

		$tag = $this->scriptTag();
		if($tag === '') return;

		$event->return = preg_replace('#</head>#i', $tag . '</head>', $html, 1);
	}

	/**
	 * Re-ask Asyntai whether the bar may render, after the page has been sent.
	 *
	 * ProcessWire::finished runs after index.php has echoed the page, so under
	 * PHP-FPM the connection is handed back first. Under mod_php it stays open,
	 * which is why refreshFromSite() lets only one visitor pay for a slow
	 * answer rather than all of them.
	 *
	 * @param HookEvent $event
	 */
	public function hookFinished(HookEvent $event) {
		if($event) {} // unused
		if($this->siteId() === '' || self::isProbeRequest()) return;
		if(function_exists('fastcgi_finish_request')) {
			@fastcgi_finish_request();
		} else {
			@flush();
		}
		try {
			$this->refreshFromSite();
		} catch(\Throwable $e) {
			// Nothing here may ever surface to a visitor: the page has
			// already been sent, and this is bookkeeping.
		}
	}

	/**
	 * Everything needed to render, or null when the bar must stay off.
	 *
	 * Nothing is printed at all unless Asyntai has said yes. That is the one
	 * rule this module exists to enforce: a search box that cannot answer is
	 * worse than no search box, because in replace mode it has hidden the
	 * site's own search behind it.
	 *
	 * @return array|null
	 */
	public function barConfig() {
		$siteId = $this->siteId();
		if($siteId === '' || !$this->enabled()) return null;
		return array(
			'site_id' => $siteId,
			'replace' => $this->placement() === 'replace',
			'selector' => $this->setting('selector'),
			'accent' => $this->setting('accent'),
			'placeholder' => $this->setting('placeholder'),
		);
	}

	/**
	 * The script tag for the head, or an empty string while the bar is off.
	 *
	 * @return string
	 */
	public function scriptTag() {
		$config = $this->barConfig();
		if($config === null) return '';
		$sanitizer = $this->wire('sanitizer');

		$attrs = array(
			'src' => $this->scriptUrl(),
			'data-asyntai-id' => $config['site_id'],
		);
		if($config['replace']) {
			$attrs['data-replace'] = $config['selector'] !== '' ? $config['selector'] : 'auto';
		}
		if($config['accent'] !== '') $attrs['data-accent'] = $config['accent'];
		if($config['placeholder'] !== '') $attrs['data-placeholder'] = $config['placeholder'];

		$out = '<script async';
		foreach($attrs as $name => $value) {
			$out .= ' ' . $name . '="' . $sanitizer->entities($value) . '"';
		}
		return $out . '></script>' . "\n";
	}

	/**
	 * A container for the bar, for templates that place it themselves.
	 *
	 * Prints nothing at all while the bar is off, so a template is left
	 * exactly as it was.
	 *
	 *   echo $modules->get('AsyntaiSearch')->renderBar();
	 *
	 * @return string
	 */
	public function renderBar() {
		if($this->barConfig() === null) return '';
		return '<div data-asyntai-search></div>';
	}

	/**
	 * True while we are rendering the front page for our own probe, which
	 * exists to measure the templates and not ourselves.
	 *
	 * @return bool
	 */
	public static function isProbeRequest() {
		return isset($_SERVER['HTTP_X_ASYNTAI_PROBE']) && $_SERVER['HTTP_X_ASYNTAI_PROBE'] === '1';
	}

	// -----------------------------------------------------------------
	// Storage
	// -----------------------------------------------------------------

	/**
	 * @param string $name
	 * @param string $default
	 * @return string
	 */
	public function stateGet($name, $default = '') {
		try {
			$query = $this->wire('database')->prepare('SELECT `value` FROM `' . self::TABLE . '` WHERE `name`=:name');
			$query->bindValue(':name', $name);
			$query->execute();
			$value = $query->fetchColumn();
			$query->closeCursor();
		} catch(\Throwable $e) {
			return $default;
		}
		return ($value === false || $value === null) ? $default : (string) $value;
	}

	/**
	 * @param string $name
	 * @param string $value
	 * @return bool
	 */
	public function stateSet($name, $value) {
		try {
			$query = $this->wire('database')->prepare(
				'INSERT INTO `' . self::TABLE . '` (`name`, `value`) VALUES (:name, :value) ' .
				'ON DUPLICATE KEY UPDATE `value`=VALUES(`value`)'
			);
			$query->bindValue(':name', $name);
			$query->bindValue(':value', (string) $value);
			$query->execute();
		} catch(\Throwable $e) {
			return false;
		}
		return true;
	}

	/**
	 * @param string $name
	 */
	public function stateForget($name) {
		try {
			$query = $this->wire('database')->prepare('DELETE FROM `' . self::TABLE . '` WHERE `name`=:name');
			$query->bindValue(':name', $name);
			$query->execute();
		} catch(\Throwable $e) {
			// A row we could not delete is a row the next connect overwrites.
		}
	}

	/**
	 * @return string
	 */
	public function siteId() {
		return trim($this->stateGet('site_id'));
	}

	// -----------------------------------------------------------------
	// Settings the site owner chose
	// -----------------------------------------------------------------

	/**
	 * @param string $name One of selector, accent, placeholder.
	 * @return string
	 */
	public function setting($name) {
		return trim($this->stateGet('setting_' . $name));
	}

	/**
	 * Where the bar goes.
	 *
	 *   'replace'  take the place of the search box the templates already show
	 *   'manual'   render only where a template calls renderBar()
	 *
	 * Defaults to 'replace', which does nothing at all on a template with no
	 * search box and therefore never changes a site behind its owner's back.
	 *
	 * @return string
	 */
	public function placement() {
		$value = $this->stateGet('setting_placement', 'replace');
		return $value === 'manual' ? 'manual' : 'replace';
	}

	/**
	 * @param array $values placement, selector, accent, placeholder
	 */
	public function saveSettings(array $values) {
		$sanitizer = $this->wire('sanitizer');
		$placement = isset($values['placement']) && $values['placement'] === 'manual' ? 'manual' : 'replace';
		$selector = isset($values['selector']) ? $sanitizer->text($values['selector'], array('maxLength' => 200)) : '';
		$placeholder = isset($values['placeholder']) ? $sanitizer->text($values['placeholder'], array('maxLength' => 120)) : '';
		$accent = isset($values['accent']) ? trim((string) $values['accent']) : '';
		// The colour goes straight into an attribute, so only a colour is kept.
		if($accent !== '' && !preg_match('/^#[0-9a-fA-F]{3}([0-9a-fA-F]{3})?$/', $accent)) $accent = '';

		$this->stateSet('setting_placement', $placement);
		$this->stateSet('setting_selector', $selector);
		$this->stateSet('setting_placeholder', $placeholder);
		$this->stateSet('setting_accent', $accent);
	}

	// -----------------------------------------------------------------
	// The one question we ask Asyntai
	// -----------------------------------------------------------------

	/**
	 * The last answer, or null when there has never been one.
	 *
	 * @return array|null
	 */
	public function status() {
		$raw = $this->stateGet('status');
		if($raw === '') return null;
		$decoded = json_decode($raw, true);
		return is_array($decoded) ? $decoded : null;
	}

	/**
	 * May the bar render on the public site right now?
	 *
	 * FALSE while we have never had an answer, on purpose. A bar that cannot
	 * answer is worse than no bar, because in replace mode it has hidden the
	 * template's own search box behind it.
	 *
	 * @return bool
	 */
	public function enabled() {
		$status = $this->status();
		return $status !== null && !empty($status['enabled']);
	}

	/**
	 * Re-ask Asyntai and store the answer.
	 *
	 * Returns the answer, or null when the call failed, in which case the
	 * previous answer is kept: a network blip must not switch a working site's
	 * search off.
	 *
	 * @param int $timeout Seconds to wait for Asyntai.
	 * @return array|null
	 */
	public function refresh($timeout = 10) {
		$siteId = $this->siteId();
		if($siteId === '') {
			$this->stateForget('status');
			$this->stateForget('status_at');
			return null;
		}

		$body = $this->httpGet(
			$this->origin() . '/api/v1/search-widget/status/?widget_id=' . rawurlencode($siteId),
			$timeout
		);
		if($body === null) return null;

		$decoded = json_decode($body, true);
		if(!is_array($decoded) || !array_key_exists('enabled', $decoded)) return null;

		$this->stateSet('status', json_encode($decoded));
		$this->stateSet('status_at', (string) time());
		return $decoded;
	}

	/**
	 * Refresh only when the stored answer is older than Asyntai asked us to
	 * keep it. For the settings screen, where somebody is waiting and wants
	 * current information.
	 *
	 * @return array|null
	 */
	public function refreshIfStale() {
		$status = $this->status();
		if($status === null) return $this->refresh();
		$age = time() - (int) $this->stateGet('status_at', '0');
		return $age >= $this->maxAge($status) ? $this->refresh() : $status;
	}

	/**
	 * The same thing, from an ordinary page on the public site.
	 *
	 * ProcessWire has no cron of its own we can count on, so the refresh rides
	 * on ordinary traffic, and that makes the cost of a slow answer
	 * everybody's problem. Two rules keep it small.
	 *
	 * The stamp is written BEFORE the call, not after. Otherwise a server that
	 * accepts the connection and then says nothing makes EVERY visitor wait
	 * the full timeout, because none of them ever gets to record an attempt.
	 * With the stamp claimed first, one visitor waits and the rest sail past.
	 *
	 * And the timeout is short. On the settings screen ten seconds is patience;
	 * on a visitor's page it is a page nobody waits for.
	 */
	public function refreshFromSite() {
		$status = $this->status();
		$age = time() - (int) $this->stateGet('status_at', '0');
		if($status !== null && $age < $this->maxAge($status)) return;
		// Claim the attempt first. If the call then fails, the next check is a
		// whole interval away rather than on the very next page view.
		$this->stateSet('status_at', (string) time());
		$this->refresh(4);
	}

	/**
	 * @param array $status
	 * @return int
	 */
	protected function maxAge(array $status) {
		$maxAge = isset($status['cache_seconds']) ? (int) $status['cache_seconds'] : 3600;
		return $maxAge < 30 ? 30 : $maxAge;
	}

	/**
	 * A sentence for the settings screen.
	 *
	 * Known reasons are worded here, in the module. An unknown reason falls
	 * back to whatever Asyntai sent, which is what lets a new reason appear
	 * without a new release of this module.
	 *
	 * @param array|null $status
	 * @return string
	 */
	public function statusMessage($status) {
		if(!is_array($status)) return $this->_('Not connected yet.');

		if(!empty($status['enabled'])) {
			$products = (int) (isset($status['products']) ? $status['products'] : 0);
			// A site with no shop is still perfectly searchable, and telling a
			// magazine it is "searching 0 products" would read as a fault.
			if($products < 1) return $this->_('Searching your pages.');
			return sprintf($this->_('Searching %s products, plus your pages.'), number_format($products));
		}

		$reason = isset($status['reason']) ? $status['reason'] : '';
		switch($reason) {
			case 'plan':
				return $this->_('Your plan does not include the AI Search Bar yet. Your usual site search is still running, so nothing on your site has changed.');
			case 'limit':
				return $this->_('You have used all your replies for this month. Your usual site search is still running, and the bar comes back when your allowance resets.');
			case 'no_products':
				return $this->_('We are reading your site. This takes a few minutes, then the bar switches on by itself.');
			case 'unknown_widget':
				return $this->_('This site is not connected to Asyntai any more. Connect it again above.');
		}

		return !empty($status['message'])
			? strip_tags((string) $status['message'])
			: $this->_('The search bar is not running.');
	}

	// -----------------------------------------------------------------
	// The owner's own bar, on a link
	// -----------------------------------------------------------------

	/**
	 * The address of this site's own search bar, carrying proof that this site
	 * asked for it.
	 *
	 * Signed rather than relying on a session: the owner is signed in to
	 * ProcessWire, not necessarily to Asyntai, and a link that lands on a
	 * sign-in form is a link nobody follows. Empty without a secret, which
	 * hides the panel rather than offering a door that does not open.
	 *
	 * @return string
	 */
	public function previewUrl() {
		$siteId = $this->siteId();
		$secret = $this->stateGet('secret');
		if($siteId === '' || $secret === '') return '';
		$expiry = time() + 1500;
		return $this->origin() . '/ai-search-bar/preview/?' . http_build_query(array(
			'widget_id' => $siteId,
			'token' => $expiry . '.' . hash_hmac('sha256', $siteId . ':' . $expiry, $secret),
		));
	}

	// -----------------------------------------------------------------
	// Does this site even have a search box?
	// -----------------------------------------------------------------

	/**
	 * Whether the front page shows a search box, as best we can tell.
	 *
	 * Replace mode only does anything if the templates put a search box on
	 * the page, and a ProcessWire site has exactly the search box its
	 * developer wrote, which may be none. Without this the settings screen
	 * would say "Live on your site" while the visitor saw no change at all.
	 *
	 * Returns null when we could not look, which is treated as "say nothing":
	 * a failed request must never turn into advice about somebody's templates.
	 *
	 * @param bool $fresh Ignore the stored answer.
	 * @return bool|null
	 */
	public function siteHasSearch($fresh = false) {
		if(!$fresh) {
			$cached = $this->cachedProbe();
			if($cached !== null) return $cached;
		}

		$html = $this->httpGet($this->siteUrl() . '/', 10, array('x-asyntai-probe' => '1'), 'text/html');
		if($html === null) return null;

		$found = self::htmlHasSearch($html);
		if($found === null) return null;
		$this->stateSet('probe', $found ? '1' : '0');
		$this->stateSet('probe_at', (string) time());
		return $found;
	}

	/**
	 * @return bool|null
	 */
	public function cachedProbe() {
		$at = (int) $this->stateGet('probe_at', '0');
		if(!$at || (time() - $at) > 43200) return null;
		$raw = $this->stateGet('probe');
		return $raw === '' ? null : ($raw === '1');
	}

	/**
	 * The same test the widget makes in the browser, done on the HTML.
	 *
	 * Deliberately loose. A false "yes" costs nothing, because the owner then
	 * simply sees no hint; a false "no" would send them off editing a
	 * template they never needed to touch.
	 *
	 * @param string $html
	 * @return bool|null
	 */
	public static function htmlHasSearch($html) {
		if(!is_string($html) || $html === '') return null;
		if(preg_match('#<form[^>]*role=["\']search["\']#i', $html)) return true;
		if(preg_match('#<input[^>]*type=["\']search["\']#i', $html)) return true;
		// What the site profiles that ship with ProcessWire name the input.
		if(preg_match('#<input[^>]*name=["\']q["\']#i', $html)) return true;
		return false;
	}

	/**
	 * The public address of this site, without a trailing slash.
	 *
	 * @return string
	 */
	public function siteUrl() {
		$home = $this->wire('pages')->get('/');
		$url = $home && $home->id ? $home->httpUrl : '';
		if($url === '') $url = $this->wire('input')->httpHostUrl() . $this->wire('config')->urls->root;
		return rtrim((string) $url, '/');
	}

	// -----------------------------------------------------------------
	// HTTP
	// -----------------------------------------------------------------

	/**
	 * One transport, not three in a row.
	 *
	 * WireHttp tries curl, then fopen, then a socket, and each of them waits
	 * the full timeout when the far end never answers. Measured with a dead
	 * origin: a four second timeout became a twelve second page for the one
	 * visitor who pays for the refresh. One transport keeps it at four.
	 *
	 * @return array
	 */
	protected function httpOptions() {
		if(function_exists('curl_init')) return array('use' => 'curl');
		if(ini_get('allow_url_fopen')) return array('use' => 'fopen');
		return array('use' => 'socket');
	}

	/**
	 * Body of a GET, or null on any failure.
	 *
	 * @param string $url
	 * @param int $timeout
	 * @param array $headers
	 * @param string $accept
	 * @return string|null
	 */
	public function httpGet($url, $timeout = 10, array $headers = array(), $accept = 'application/json') {
		try {
			$http = new WireHttp();
			$this->wire($http);
			$http->setTimeout($timeout);
			$http->setHeader('accept', $accept);
			foreach($headers as $name => $value) $http->setHeader($name, $value);
			$body = $http->get($url, array(), $this->httpOptions());
		} catch(\Throwable $e) {
			return null;
		}
		$code = (int) $http->getHttpCode();
		if($body === false || $code < 200 || $code > 299) return null;
		return (string) $body;
	}

	/**
	 * Body of a JSON POST, or null on any failure.
	 *
	 * @param string $url
	 * @param array $payload
	 * @param int $timeout
	 * @return string|null
	 */
	public function httpPostJson($url, array $payload, $timeout = 15) {
		try {
			$http = new WireHttp();
			$this->wire($http);
			$http->setTimeout($timeout);
			$http->setHeader('content-type', 'application/json');
			$http->setHeader('accept', 'application/json');
			$body = $http->post($url, json_encode($payload), $this->httpOptions());
		} catch(\Throwable $e) {
			return null;
		}
		$code = (int) $http->getHttpCode();
		if($body === false || $code < 200 || $code > 299) return null;
		return (string) $body;
	}

	// -----------------------------------------------------------------
	// Install
	// -----------------------------------------------------------------

	public function ___install() {
		$this->wire('database')->exec(
			'CREATE TABLE IF NOT EXISTS `' . self::TABLE . '` (' .
			'`name` VARCHAR(64) NOT NULL, ' .
			'`value` TEXT NOT NULL, ' .
			'PRIMARY KEY (`name`)' .
			') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4'
		);
	}

	/**
	 * Everything goes, the table included. A secret kept after an uninstall
	 * can only ever sign a link nobody should follow.
	 */
	public function ___uninstall() {
		$this->wire('database')->exec('DROP TABLE IF EXISTS `' . self::TABLE . '`');
	}
}
