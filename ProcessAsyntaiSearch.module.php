<?php namespace ProcessWire;

/**
 * The settings screen and the connect handshake behind it.
 *
 * The handshake, in order:
 *   1. "Connect" calls this module's own prepare/ URL. PHP makes a preview
 *      secret and parks it at Asyntai under a one-time token. No account
 *      exists yet, so nothing is linked to anybody.
 *   2. The browser opens the Asyntai sign-in window with that same token.
 *   3. PHP polls Asyntai for the token. Once the owner has signed in, the
 *      answer carries their site id.
 *
 * Every call from the browser lands on this site's own admin URL. Nothing is
 * ever fetched from Asyntai as a script, so no code from another server runs
 * inside the admin.
 *
 * @copyright Asyntai
 * @license MIT
 */
class ProcessAsyntaiSearch extends Process implements Module {

	/** How long a handshake token stays valid. */
	const STATE_TTL = 900;

	public static function getModuleInfo() {
		return array(
			'title' => 'Asyntai AI Search',
			'version' => '1.0.0',
			'summary' => 'Connect your site to Asyntai and choose where the AI search bar goes.',
			'author' => 'Asyntai',
			'href' => 'https://asyntai.com/documentation/processwire-ai-search/',
			'icon' => 'search',
			'requires' => array('AsyntaiSearch'),
			'permission' => 'asyntai-search',
			'permissions' => array(
				'asyntai-search' => 'Manage Asyntai AI Search',
			),
			'page' => array(
				'name' => 'asyntai-search',
				'parent' => 'setup',
				'title' => 'Asyntai AI Search',
			),
		);
	}

	/**
	 * @return AsyntaiSearch
	 */
	protected function search() {
		return $this->wire('modules')->get('AsyntaiSearch');
	}

	// -----------------------------------------------------------------
	// The screen
	// -----------------------------------------------------------------

	public function ___execute() {
		$search = $this->search();
		$sanitizer = $this->wire('sanitizer');
		$siteId = $search->siteId();
		$status = $siteId !== '' ? $search->refreshIfStale() : null;

		$reason = isset($status['reason']) ? $status['reason'] : '';
		if($status !== null && !empty($status['enabled'])) {
			$state = 'live';
		} else if($reason === 'no_products') {
			$state = 'setting_up';
		} else if($reason === 'plan' || $reason === 'limit') {
			$state = 'blocked';
		} else {
			$state = 'unknown';
		}

		$dots = array('live' => 'on', 'setting_up' => 'busy', 'blocked' => 'busy', 'unknown' => 'off');
		$headings = array(
			'live' => $this->_('Live on your site'),
			'setting_up' => $this->_('Setting up your site'),
			'blocked' => $this->_('Connected, but not on your site yet'),
			'unknown' => $this->_('We could not reach Asyntai just now'),
		);
		$message = $state === 'unknown'
			? $this->_('Your site is still connected. We will check again shortly, and nothing on your site has changed in the meantime.')
			: $search->statusMessage($status);

		$out = $this->styles();
		$out .= '<div class="asyntai-wrap">';
		$out .= '<div id="asyntai-alert" class="asyntai-alert" style="display:none;"></div>';

		if($this->wire('input')->get('saved')) {
			$out .= '<div class="asyntai-alert asyntai-alert-ok">' . $this->_('Settings saved.') . '</div>';
		}

		if($siteId === '') {
			$out .= '<div class="asyntai-panel asyntai-hero">';
			$out .= '<h3>' . $this->_('Connect your Asyntai account') . '</h3>';
			$out .= '<p>' . $this->_('Sign in, or create a free account. We read your pages, and the bar switches on by itself when they are ready.') . '</p>';
			$out .= '<p><button type="button" id="asyntai-connect" class="asyntai-btn">' . $this->_('Connect Asyntai') . '</button></p>';
			$out .= '<p class="asyntai-fine">' . $this->_('We only ever read your site. Nothing in it is changed.') . '</p>';
			$out .= '</div>';
			$out .= '<div class="asyntai-points">';
			$out .= '<div class="asyntai-point">' . $this->_('Pages, articles and products in one search box.') . '</div>';
			$out .= '<div class="asyntai-point">' . $this->_('Nothing to paste. Nothing to set up.') . '</div>';
			$out .= '<div class="asyntai-point">' . $this->_('If your allowance runs out, your usual search takes over.') . '</div>';
			$out .= '</div>';
		} else {
			$dashboard = !empty($status['dashboard_url']) ? $status['dashboard_url'] : 'https://asyntai.com/dashboard';
			$analytics = !empty($status['analytics_url']) ? $status['analytics_url'] : 'https://asyntai.com/ai-search-analytics/';

			$out .= '<div class="asyntai-panel">';
			$out .= '<p class="asyntai-state"><span class="asyntai-dot ' . $dots[$state] . '"></span>' . $headings[$state] . '</p>';
			$out .= '<p class="asyntai-detail">' . $sanitizer->entities($message) . '</p>';
			if($state === 'live' && !empty($status['monthly_limit'])) {
				$out .= '<p class="asyntai-detail">' . sprintf(
					$this->_('%1$s of your %2$s monthly replies left. Searches and chat replies share this allowance.'),
					number_format((int) (isset($status['searches_left']) ? $status['searches_left'] : 0)),
					number_format((int) $status['monthly_limit'])
				) . '</p>';
			}
			$out .= '<p class="asyntai-links">';
			$out .= '<a href="' . $sanitizer->entities($dashboard) . '" target="_blank" rel="noopener">' . $this->_('Open your Asyntai dashboard') . '</a>';
			if($state === 'live') {
				$out .= '<a href="' . $sanitizer->entities($analytics) . '" target="_blank" rel="noopener">' . $this->_('See what visitors searched for') . '</a>';
			}
			$out .= '<a href="#" id="asyntai-disconnect" class="asyntai-danger">' . $this->_('Disconnect this site') . '</a>';
			$out .= '</p>';
			$out .= '</div>';

			$previewUrl = $search->previewUrl();
			if($previewUrl !== '') {
				$out .= '<div class="asyntai-panel">';
				$out .= '<h3>' . $this->_('Try it on your own content') . '</h3>';
				$out .= '<p class="asyntai-detail">' . $this->_('Open your real search bar and type something a visitor would look for. Searches you run there are not counted against your monthly allowance.') . '</p>';
				$out .= '<p><a class="asyntai-btn" href="' . $sanitizer->entities($previewUrl) . '" target="_blank" rel="noopener">' . $this->_('Try your search bar') . '</a></p>';
				$out .= '</div>';
			}

			// Shown only when we looked at the front page and found no search
			// box. Silent when the probe failed: telling somebody their
			// templates lack a search box because our own request timed out is
			// worse than saying nothing at all.
			if($state === 'live' && $search->placement() === 'replace' && $search->siteHasSearch() === false) {
				$out .= '<div class="asyntai-panel asyntai-hint"><p class="asyntai-detail">' . sprintf(
					$this->_('Your templates do not show a search box on the front page, so there is nothing for the bar to replace yet. Put %s in your template where the bar should appear, and set Where the bar goes to Only where my templates put it.'),
					'<code>' . $sanitizer->entities("<?= \$modules->get('AsyntaiSearch')->renderBar() ?>") . '</code>'
				) . '</p></div>';
			}

			$out .= '<div class="asyntai-panel">';
			$out .= '<h3>' . $this->_('Settings') . '</h3>';
			$out .= $this->settingsForm()->render();
			$out .= '</div>';

			$out .= '<div class="asyntai-panel">';
			$out .= '<h3>' . $this->_('In your templates') . '</h3>';
			$out .= '<p class="asyntai-detail">' . $this->_('To put the bar somewhere of your own choosing, add this where it should appear. It prints nothing while the bar is off.') . '</p>';
			$out .= '<p><code>' . $sanitizer->entities("<?= \$modules->get('AsyntaiSearch')->renderBar() ?>") . '</code></p>';
			$out .= '</div>';
		}

		$out .= '</div>';
		$out .= $this->script();
		return $out;
	}

	/**
	 * @return InputfieldForm
	 */
	protected function settingsForm() {
		$modules = $this->wire('modules');
		$search = $this->search();

		/** @var InputfieldForm $form */
		$form = $modules->get('InputfieldForm');
		$form->attr('action', './save/');
		$form->attr('method', 'post');
		$form->attr('id', 'asyntai-settings');

		/** @var InputfieldSelect $f */
		$f = $modules->get('InputfieldSelect');
		$f->attr('name', 'placement');
		$f->label = $this->_('Where the bar goes');
		$f->description = $this->_('Replace mode takes the place of the search box your templates already show. Pressing Enter without picking a result still opens your usual search page.');
		$f->addOption('replace', $this->_('In place of my search box'));
		$f->addOption('manual', $this->_('Only where my templates put it'));
		$f->attr('value', $search->placement());
		$f->required = true;
		$form->add($f);

		/** @var InputfieldText $f */
		$f = $modules->get('InputfieldText');
		$f->attr('name', 'selector');
		$f->label = $this->_('Search box to replace');
		$f->description = $this->_('Leave empty and we find it. Fill in a CSS selector only if we pick the wrong one.');
		$f->attr('placeholder', 'form[role=search]');
		$f->attr('value', $search->setting('selector'));
		$f->collapsed = Inputfield::collapsedBlank;
		$form->add($f);

		/** @var InputfieldText $f */
		$f = $modules->get('InputfieldText');
		$f->attr('name', 'placeholder');
		$f->label = $this->_('Placeholder text');
		$f->description = $this->_('Leave empty and each visitor sees it in their own language.');
		$f->attr('value', $search->setting('placeholder'));
		$f->collapsed = Inputfield::collapsedBlank;
		$form->add($f);

		/** @var InputfieldText $f */
		$f = $modules->get('InputfieldText');
		$f->attr('name', 'accent');
		$f->label = $this->_('Accent colour');
		$f->description = $this->_('Leave empty to use the colour set in your Asyntai dashboard.');
		$f->attr('placeholder', '#111111');
		$f->attr('value', $search->setting('accent'));
		$f->columnWidth = 50;
		$f->collapsed = Inputfield::collapsedBlank;
		$form->add($f);

		/** @var InputfieldSubmit $f */
		$f = $modules->get('InputfieldSubmit');
		$f->attr('name', 'submit_save');
		$f->attr('value', $this->_('Save'));
		$form->add($f);

		return $form;
	}

	/**
	 * The settings form posts here. A plain form POST, no JS needed.
	 */
	public function ___executeSave() {
		$input = $this->wire('input');
		if(!$input->requestMethod('POST')) throw new Wire404Exception();

		$form = $this->settingsForm();
		// processInput checks the CSRF token that the form rendered.
		$form->processInput($input->post);

		$this->search()->saveSettings(array(
			'placement' => (string) $form->get('placement')->attr('value'),
			'selector' => (string) $form->get('selector')->attr('value'),
			'placeholder' => (string) $form->get('placeholder')->attr('value'),
			'accent' => (string) $form->get('accent')->attr('value'),
		));

		$this->wire('session')->redirect($this->wire('page')->url . '?saved=1');
	}

	// -----------------------------------------------------------------
	// The handshake, one URL per step
	// -----------------------------------------------------------------

	/**
	 * Park a fresh preview secret at Asyntai and hand the browser the sign-in
	 * address.
	 */
	public function ___executePrepare() {
		$this->requireAjaxPost();
		$search = $this->search();

		$state = 'pw_' . bin2hex(random_bytes(12));

		// Made here and sent once, in this request body, which is the only hop
		// of the handshake that never passes through a browser. With it this
		// site can prove a preview belongs to it without depending on a cookie
		// surviving inside somebody else's frame.
		$secret = bin2hex(random_bytes(24));

		$body = $search->httpPostJson($search->origin() . '/api/v1/wp-search/stage/', array(
			'state' => $state,
			'site_url' => $search->siteUrl(),
			'consumer_key' => '',
			'consumer_secret' => '',
			'plugin_secret' => $secret,
			'platform' => 'processwire',
			'product' => 'search',
		));

		if($body === null) {
			return $this->json(array('error' => $this->_('Could not reach Asyntai. Check that this site can make outgoing HTTPS requests.')), 502);
		}

		// Kept only after Asyntai accepted it, so a failed handshake cannot
		// leave this site signing tokens with a secret nobody knows.
		$search->stateSet('secret', $secret);
		$search->stateSet('state', $state);
		$search->stateSet('state_at', (string) time());

		$user = $this->wire('user');
		$lang = '';
		if($user && $user->language && $user->language->name !== 'default') {
			$lang = substr((string) $user->language->name, 0, 2);
		}

		$url = $search->origin() . '/wp-auth?' . http_build_query(array(
			'state' => $state,
			'site_url' => $search->siteUrl(),
			'platform' => 'processwire',
			// Which product brought them, kept apart from which platform:
			// this is what separates a search install from a chat install
			// in the signup numbers.
			'product' => 'search',
			'wp_email' => $user ? (string) $user->email : '',
			'lang' => $lang,
		));

		return $this->json(array('state' => $state, 'url' => $url));
	}

	/**
	 * Has the owner finished signing in?
	 */
	public function ___executePoll() {
		$this->requireAjaxPost();
		$search = $this->search();

		$state = trim((string) $this->wire('input')->post('state'));
		$stored = $search->stateGet('state');
		$startedAt = (int) $search->stateGet('state_at', '0');

		// Only the token this site just generated is ever polled, so a guessed
		// or replayed token cannot be used to read somebody else's handshake.
		if($state === '' || $state !== $stored) {
			return $this->json(array('error' => 'Unknown handshake'), 400);
		}
		if(time() - $startedAt > self::STATE_TTL) {
			return $this->json(array('error' => $this->_('This connection attempt has expired. Please press Connect again.')), 410);
		}

		$body = $search->httpGet($search->origin() . '/api/v1/wp-search/connect-status/?state=' . rawurlencode($state));
		if($body === null) return $this->json(array('ready' => false));
		$decoded = json_decode($body, true);
		if(!is_array($decoded) || empty($decoded['ready']) || empty($decoded['data']['site_id'])) {
			return $this->json(array('ready' => false));
		}

		return $this->json(array(
			'ready' => true,
			'site_id' => (string) $decoded['data']['site_id'],
			'account_email' => (string) (isset($decoded['data']['account_email']) ? $decoded['data']['account_email'] : ''),
		));
	}

	/**
	 * Remember the site id and ask Asyntai for a first status.
	 */
	public function ___executeFinish() {
		$this->requireAjaxPost();
		$search = $this->search();
		$input = $this->wire('input');

		$siteId = trim((string) $input->post('site_id'));
		// The id is ours, so its shape is known. Anything else is a caller
		// that did not come from the poll above.
		if($siteId === '' || !preg_match('/^[A-Za-z0-9_-]{6,64}$/', $siteId)) {
			return $this->json(array('error' => 'Invalid site id'), 400);
		}

		$search->stateSet('site_id', $siteId);
		$search->stateSet('account_email', $this->wire('sanitizer')->email((string) $input->post('account_email')));
		$search->stateForget('state');
		$search->stateForget('state_at');
		$search->refresh();

		return $this->json(array('ok' => true));
	}

	/**
	 * Forget this site's connection. The secret goes with it, because a secret
	 * kept after a disconnect can only ever sign a link nobody should follow.
	 */
	public function ___executeDisconnect() {
		$this->requireAjaxPost();
		$search = $this->search();
		foreach(array('site_id', 'secret', 'status', 'status_at', 'state', 'state_at', 'account_email', 'probe', 'probe_at') as $key) {
			$search->stateForget($key);
		}
		return $this->json(array('ok' => true));
	}

	/**
	 * The handshake URLs answer POST from this admin only. A GET, or a POST
	 * without the session's token, is a 404 or a CSRF error, never a page.
	 */
	protected function requireAjaxPost() {
		$input = $this->wire('input');
		if(!$input->requestMethod('POST') || !$this->wire('config')->ajax) throw new Wire404Exception();
		$this->wire('session')->CSRF->validate();
	}

	/**
	 * @param array $data
	 * @param int $status
	 * @return string
	 */
	protected function json(array $data, $status = 200) {
		http_response_code($status);
		header('Content-Type: application/json; charset=utf-8');
		header('Cache-Control: no-store');
		return json_encode($data);
	}

	// -----------------------------------------------------------------
	// Markup
	// -----------------------------------------------------------------

	protected function styles() {
		return '<style>
.asyntai-wrap{max-width:820px}
.asyntai-panel{background:#fff;border:1px solid #e0e0e0;padding:20px 22px;margin:0 0 16px}
.asyntai-panel h3{margin:0 0 10px;font-size:12px;font-weight:700;text-transform:uppercase;letter-spacing:.08em;color:#6b6b6b}
.asyntai-hero h3{font-size:20px;font-weight:700;text-transform:none;letter-spacing:-.02em;color:#111}
.asyntai-hero p{color:#555;font-size:14px;max-width:94ch}
.asyntai-fine{color:#757575;font-size:12px;margin-bottom:0}
.asyntai-btn{display:inline-block;background:#111;color:#fff;border:1px solid #111;padding:10px 20px;font-size:14px;font-weight:600;cursor:pointer;text-decoration:none;line-height:1.4;border-radius:0}
.asyntai-btn:hover,.asyntai-btn:focus{background:#000;color:#fff;text-decoration:none}
.asyntai-points{display:flex;gap:1px;background:#e0e0e0;border:1px solid #e0e0e0;flex-wrap:wrap;margin:0 0 16px}
.asyntai-point{background:#fff;padding:16px 18px;flex:1 1 200px;color:#555;font-size:13px}
.asyntai-state{margin:0 0 6px;font-size:15px;font-weight:600;color:#111}
.asyntai-dot{display:inline-block;width:8px;height:8px;margin-right:9px;vertical-align:middle}
.asyntai-dot.on{background:#1a7f37}.asyntai-dot.busy{background:#bf8700}.asyntai-dot.off{background:#8a8a8a}
.asyntai-detail{margin:0 0 4px;color:#555;max-width:68ch}
.asyntai-links{margin:10px 0 0;display:flex;gap:20px;flex-wrap:wrap}
.asyntai-links a{color:#555}.asyntai-danger{color:#b32d2e}
.asyntai-hint{background:#fafafa}
.asyntai-alert{border:1px solid #e0e0e0;border-left-width:3px;padding:10px 14px;margin:0 0 16px;background:#fff}
.asyntai-alert-ok{border-left-color:#1a7f37}
.asyntai-panel code{font-size:12px}
.asyntai-panel .InputfieldForm{margin-top:4px}
@media (max-width:782px){.asyntai-points{display:block}}
</style>';
	}

	/**
	 * The handshake in the browser. Every call goes to this page's own URL
	 * with the session's CSRF token, and the poll runs through PHP.
	 */
	protected function script() {
		$csrf = $this->wire('session')->CSRF;
		$config = array(
			'base' => $this->wire('page')->url,
			'tokenName' => $csrf->getTokenName(),
			'tokenValue' => $csrf->getTokenValue(),
			'strings' => array(
				'preparing' => $this->_('Preparing...'),
				'waiting' => $this->_('Waiting for you to finish in the Asyntai window...'),
				'saving' => $this->_('Connected. Saving...'),
				'blocked' => $this->_('Your browser blocked the pop-up. Allow pop-ups and try again.'),
				'failed' => $this->_('Could not connect. Please try again.'),
				'timeout' => $this->_('Timed out waiting for the Asyntai window. Please try again.'),
				'signedOut' => $this->_('ProcessWire signed you out. Please log in again, then try once more.'),
				'confirm' => $this->_('Disconnect this site from Asyntai? The search bar stops, and your usual site search takes over.'),
			),
		);

		return '<script>
(function () {
    var cfg = ' . json_encode($config) . ';
    var strings = cfg.strings;
    var popup = null;

    function say(message, ok) {
        var box = document.getElementById("asyntai-alert");
        if (!box) { return; }
        box.style.display = "block";
        box.style.borderLeftColor = ok ? "#1a7f37" : "#b32d2e";
        box.textContent = message;
    }

    // Every call is a POST to this page\'s own URL, with the session token
    // in the body. A lost session answers with the login page, which is not
    // JSON, and no amount of waiting brings the session back.
    function call(action, data) {
        var body = new URLSearchParams();
        body.set(cfg.tokenName, cfg.tokenValue);
        Object.keys(data || {}).forEach(function (key) { body.set(key, data[key]); });
        return fetch(cfg.base + action + "/", {
            method: "POST",
            credentials: "same-origin",
            headers: { "X-Requested-With": "XMLHttpRequest" },
            body: body
        }).then(function (response) {
            return response.text().then(function (raw) {
                var parsed;
                try { parsed = JSON.parse(raw); }
                catch (e) { var lost = new Error(strings.signedOut); lost.signedOut = true; throw lost; }
                // ProcessWire itself answers {error: true} when the session
                // is gone or its token no longer matches. Our own errors are
                // strings, so the two are told apart by type.
                if (parsed && parsed.error === true) {
                    var gone = new Error(strings.signedOut); gone.signedOut = true; throw gone;
                }
                if (!response.ok || (parsed && parsed.error)) {
                    var message = parsed && (parsed.message || parsed.error);
                    throw new Error(typeof message === "string" ? message : strings.failed);
                }
                return parsed || {};
            });
        });
    }

    // The window must be opened inside the click, before any network call,
    // or the browser treats it as unrequested and blocks it.
    function connect() {
        popup = window.open("about:blank", "asyntai_connect", "width=820,height=740,scrollbars=yes,resizable=yes");
        if (!popup) { say(strings.blocked, false); return; }
        say(strings.preparing, true);

        call("prepare").then(function (data) {
            popup.location = data.url;
            say(strings.waiting, true);
            poll(data.state, 0);
        }).catch(function (error) {
            if (popup) { try { popup.close(); } catch (e) {} }
            say(error.message || strings.failed, false);
        });
    }

    function poll(state, attempt) {
        if (attempt > 150) { say(strings.timeout, false); return; }

        call("poll", { state: state }).then(function (data) {
            if (data && data.ready && data.site_id) {
                say(strings.saving, true);
                return call("finish", { site_id: data.site_id, account_email: data.account_email || "" })
                    .then(function () { window.location.reload(); });
            }
            setTimeout(function () { poll(state, attempt + 1); }, 2000);
        }).catch(function (error) {
            if (error && error.signedOut) {
                if (popup) { try { popup.close(); } catch (e) {} }
                say(error.message, false);
                return;
            }
            setTimeout(function () { poll(state, attempt + 1); }, 3000);
        });
    }

    document.addEventListener("click", function (event) {
        var target = event.target;
        if (!target) { return; }
        if (target.id === "asyntai-connect") {
            event.preventDefault();
            connect();
            return;
        }
        if (target.id === "asyntai-disconnect") {
            event.preventDefault();
            if (!window.confirm(strings.confirm)) { return; }
            call("disconnect").then(function () {
                window.location.reload();
            }).catch(function (error) {
                say(error.message || strings.failed, false);
            });
        }
    });
})();
</script>';
	}
}
