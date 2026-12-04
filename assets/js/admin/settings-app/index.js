const { __, _n, sprintf } = wp.i18n;
const { createRoot, render, useCallback, useEffect, useMemo, useRef, useState } = wp.element;
const {
	Button,
	Modal,
	Notice,
	SelectControl,
	Spinner,
	TextControl,
	TextareaControl,
	ToggleControl,
} = wp.components;
const { apiFetch } = wp;

const appConfig = window.poweredCacheSettingsApp || {};

if (appConfig.restNonce && apiFetch.createNonceMiddleware) {
	apiFetch.use(apiFetch.createNonceMiddleware(appConfig.restNonce));
}

/**
 * Return the plugin REST path.
 *
 * @param {string} path Route path.
 *
 * @returns {string} REST path.
 */
const route = (path) => `/${appConfig.namespace || 'powered-cache/v1'}${path}`;

const sectionParam = 'section';

const databaseCleanupSettingKeys = [
	'db_cleanup_post_revisions',
	'db_cleanup_auto_drafts',
	'db_cleanup_trashed_posts',
	'db_cleanup_spam_comments',
	'db_cleanup_trashed_comments',
	'db_cleanup_expired_transients',
	'db_cleanup_all_transients',
	'db_cleanup_optimize_tables',
];

/**
 * Build a readable fallback label.
 *
 * @param {string} key Setting key.
 *
 * @returns {string} Label.
 */
const labelFromKey = (key) =>
	key
		.replace(/[_-]/g, ' ')
		.replace(/\w\S*/g, (word) => word.charAt(0).toUpperCase() + word.slice(1));

/**
 * Convert a control value into a settings value.
 *
 * @param {*}      value Field value.
 * @param {object} field Manifest field.
 *
 * @returns {*} Settings value.
 */
const normalizeControlValue = (value, field) => {
	if (field.control === 'number') {
		const numberValue = parseInt(value, 10);
		return Number.isNaN(numberValue) ? 0 : numberValue;
	}

	if (field.control === 'list') {
		return String(value)
			.split('\n')
			.map((item) => item.trim())
			.filter(Boolean);
	}

	return value;
};

/**
 * Convert a settings value into a display value.
 *
 * @param {*}      value Field value.
 * @param {object} field Manifest field.
 *
 * @returns {*} Display value.
 */
const displayValue = (value, field) => {
	if (field.control === 'list' && Array.isArray(value)) {
		return value.join('\n');
	}

	if (field.control === 'number') {
		return undefined === value || value === null ? '' : String(value);
	}

	return undefined === value || value === null ? '' : value;
};

const asArray = (value) => {
	if (Array.isArray(value)) {
		return value;
	}

	if (undefined === value || value === null) {
		return [];
	}

	return [value];
};

const orderedSectionKeys = (manifestResponse) =>
	Object.entries(manifestResponse.sections || {})
		.sort(([, first], [, second]) => first.order - second.order)
		.map(([sectionKey]) => sectionKey);

const requestedSection = () => {
	const url = new URL(window.location.href);

	return url.searchParams.get(sectionParam) || '';
};

const requestedCssGeneration = () => {
	const url = new URL(window.location.href);
	const service = url.searchParams.get('pc_css_generate') || '';

	return ['critical', 'ucss'].includes(service) ? service : '';
};

const clearCssGenerationRequest = () => {
	if (!window.history) {
		return;
	}

	const url = new URL(window.location.href);

	if (!url.searchParams.has('pc_css_generate')) {
		return;
	}

	url.searchParams.delete('pc_css_generate');
	window.history.replaceState(window.history.state || {}, '', url.toString());
};

const urlSection = (href) => {
	try {
		const url = new URL(href, window.location.href);

		if (url.searchParams.get('page') !== 'powered-cache') {
			return null;
		}

		return url.searchParams.get(sectionParam) || '';
	} catch (error) {
		return null;
	}
};

const resolveActiveSection = (manifestResponse) => {
	const sectionKeys = orderedSectionKeys(manifestResponse);
	const requested = requestedSection();

	if (sectionKeys.includes(requested)) {
		return requested;
	}

	return sectionKeys[0] || '';
};

const resolveSectionFromUrl = (manifestResponse, href) => {
	const section = urlSection(href);

	if (section === null) {
		return '';
	}

	const sectionKeys = orderedSectionKeys(manifestResponse);

	if (sectionKeys.includes(section)) {
		return section;
	}

	return sectionKeys[0] || '';
};

const syncSectionUrl = (sectionKey, replace = false) => {
	if (!sectionKey || !window.history) {
		return;
	}

	const url = new URL(window.location.href);

	if (url.searchParams.get(sectionParam) === sectionKey) {
		return;
	}

	url.searchParams.set(sectionParam, sectionKey);
	window.history[replace ? 'replaceState' : 'pushState'](
		{
			...(window.history.state || {}),
			poweredCacheSection: sectionKey,
		},
		'',
		url.toString(),
	);
};

const syncAdminMenuSection = (sectionKey, manifestResponse) => {
	if (!sectionKey || !manifestResponse || !document.querySelector) {
		return;
	}

	const submenuLinks = Array.from(
		document.querySelectorAll('#toplevel_page_powered-cache .wp-submenu a'),
	);
	const poweredCacheLinks = submenuLinks.length
		? submenuLinks
		: Array.from(document.querySelectorAll('#adminmenu a[href*="page=powered-cache"]'));
	let activeLink = null;

	poweredCacheLinks.forEach((link) => {
		const listItem = link.closest('li');
		let linkSection = '';

		linkSection = resolveSectionFromUrl(manifestResponse, link.href);

		link.classList.remove('current');

		if (listItem) {
			listItem.classList.remove('current');
		}

		if (linkSection === sectionKey) {
			activeLink = link;
		}
	});

	if (activeLink) {
		activeLink.classList.add('current');

		if (activeLink.closest('li')) {
			activeLink.closest('li').classList.add('current');
		}
	}
};

const durationUnits = [
	{
		label: __('Weeks', 'powered-cache'),
		value: 'week',
		minutes: 10080,
	},
	{
		label: __('Days', 'powered-cache'),
		value: 'day',
		minutes: 1440,
	},
	{
		label: __('Hours', 'powered-cache'),
		value: 'hour',
		minutes: 60,
	},
	{
		label: __('Minutes', 'powered-cache'),
		value: 'minute',
		minutes: 1,
	},
];

/**
 * Convert stored minutes into the largest clean duration unit.
 *
 * @param {*} minutes Stored minutes.
 *
 * @returns {object} Duration parts.
 */
const getDurationParts = (minutes) => {
	const totalMinutes = parseInt(minutes, 10);
	const safeMinutes = Number.isNaN(totalMinutes) || totalMinutes < 0 ? 0 : totalMinutes;
	const unit =
		durationUnits.find(
			(durationUnit) => safeMinutes > 0 && safeMinutes % durationUnit.minutes === 0,
		) || durationUnits[durationUnits.length - 1];

	return {
		amount: safeMinutes > 0 ? safeMinutes / unit.minutes : 0,
		unit: unit.value,
	};
};

/**
 * Convert duration control values back to minutes for storage.
 *
 * @param {*}      amount Duration amount.
 * @param {string} unit   Duration unit.
 *
 * @returns {number} Minutes.
 */
const durationToMinutes = (amount, unit) => {
	const durationAmount = parseInt(amount, 10);
	const safeAmount = Number.isNaN(durationAmount) || durationAmount < 0 ? 0 : durationAmount;
	const durationUnit =
		durationUnits.find((availableUnit) => availableUnit.value === unit) ||
		durationUnits[durationUnits.length - 1];

	return safeAmount * durationUnit.minutes;
};

const noop = () => {};

const toggleLabel = (field) =>
	field.control_label ||
	sprintf(
		/* translators: %s: setting label. */
		__('Enable %s', 'powered-cache'),
		field.label,
	);

const selectOptions = (field) => {
	if (field.options) {
		return Object.entries(field.options).map(([value, label]) => ({
			label,
			value,
		}));
	}

	return (field.enum || []).map((option) => ({
		label: (field.enum_labels && field.enum_labels[option]) || labelFromKey(option),
		value: option,
	}));
};

const fieldDocsUrl = (field) => {
	if (field.docs_url) {
		return field.docs_url;
	}

	if (!field.docs_path) {
		return '';
	}

	const fallbackBase = 'https://poweredcache.com/docs/';

	try {
		const docsUrl = new URL(appConfig.docsUrl || fallbackBase, fallbackBase);
		const basePath = docsUrl.pathname.replace(/\/$/, '');
		const fieldPath = String(field.docs_path).replace(/^\/+/, '');

		docsUrl.pathname = `${basePath}/${fieldPath}`.replace(/\/{2,}/g, '/');
		docsUrl.hash = field.docs_fragment ? `#${field.docs_fragment}` : '';

		return docsUrl.toString();
	} catch {
		const fieldPath = String(field.docs_path).replace(/^\/+/, '');
		const fragment = field.docs_fragment ? `#${field.docs_fragment}` : '';

		return `${fallbackBase}${fieldPath}${fragment}`;
	}
};

const FieldDescription = ({ field, id }) => {
	const docsUrl = fieldDocsUrl(field);

	if (!field.description && !docsUrl) {
		return null;
	}

	return (
		<p id={id} className="pc-settings-field__description">
			{field.description}
			{docsUrl && (
				<>
					{' '}
					<a
						className="pc-settings-field__docs-link"
						href={docsUrl}
						rel="noopener noreferrer"
						target="_blank"
					>
						{__('Learn more', 'powered-cache')}
					</a>
				</>
			)}
		</p>
	);
};

const conditionMatches = (condition, settings) => {
	if (!condition || !condition.key) {
		return true;
	}

	const actualValue = settings[condition.key];
	const expectedValue = condition.value;

	switch (condition.operator || 'equals') {
		case 'not_equals':
			return actualValue !== expectedValue;
		case 'in':
			return Array.isArray(expectedValue) && expectedValue.includes(actualValue);
		case 'equals':
		default:
			return actualValue === expectedValue;
	}
};

const fieldVisible = (field, settings) =>
	(field.visible_when || []).every((condition) => conditionMatches(condition, settings));

const upgradeLabel = (field) =>
	sprintf(
		/* translators: %s: setting label. */
		__('Unlock %s', 'powered-cache'),
		field.label,
	);

const objectCacheNeedsAlloptionsCheck = (backend) =>
	['memcache', 'memcached'].includes(String(backend || ''));

const textFromHtml = (html) => {
	const element = document.createElement('div');

	element.innerHTML = html || '';

	return element.textContent || element.innerText || '';
};

const MetricCard = ({ label, value, description, tone = 'neutral' }) => (
	<div className={`pc-settings-metric pc-settings-metric--${tone}`}>
		<span>{label}</span>
		<strong>{value}</strong>
		{description && <p>{description}</p>}
	</div>
);

const SystemStatusPanel = ({ onSelectSection = () => {}, systemStatus = {} }) => {
	const checks = Array.isArray(systemStatus.checks) ? systemStatus.checks : [];

	if (!checks.length) {
		return null;
	}

	const counts = systemStatus.counts || {};
	const summaryStatus = systemStatus.status || 'good';
	const statusLabel = {
		good: __('Ready', 'powered-cache'),
		warning: __('Needs attention', 'powered-cache'),
		info: __('Review', 'powered-cache'),
		idle: __('Idle', 'powered-cache'),
	};
	const visibleChecks = [...checks].sort((first, second) => {
		const weight = {
			warning: 0,
			info: 1,
			idle: 2,
			good: 3,
		};

		return (weight[first.status] ?? 4) - (weight[second.status] ?? 4);
	});

	return (
		<section className={`pc-settings-system pc-settings-system--${summaryStatus}`}>
			<div className="pc-settings-system__header">
				<div>
					<span className="pc-settings-badge">{__('System check', 'powered-cache')}</span>
					<h2>{__('Optimization Advisor', 'powered-cache')}</h2>
					<p>
						{__(
							'Verify the runtime pieces that keep cache, preload, and background optimization jobs reliable.',
							'powered-cache',
						)}
					</p>
				</div>
				<div className="pc-settings-system__summary">
					<span
						className={`pc-settings-status-pill pc-settings-status-pill--${summaryStatus}`}
					>
						{statusLabel[summaryStatus] || statusLabel.info}
					</span>
					<span className="pc-settings-system__count">
						{sprintf(
							/* translators: 1: warning count, 2: ready count. */
							__('%1$d attention, %2$d ready', 'powered-cache'),
							Number(counts.warning || 0),
							Number(counts.good || 0),
						)}
					</span>
				</div>
			</div>
			<div className="pc-settings-system__grid">
				{visibleChecks.map((check) => (
					<div
						className={`pc-settings-system-check pc-settings-system-check--${check.status}`}
						key={check.code}
					>
						<div className="pc-settings-system-check__title">
							<strong>{check.label || labelFromKey(check.code)}</strong>
							<span
								className={`pc-settings-status-pill pc-settings-status-pill--${check.status}`}
							>
								{statusLabel[check.status] || statusLabel.info}
							</span>
						</div>
						<p className="pc-settings-system-check__message">{check.message}</p>
						{check.description && <p>{check.description}</p>}
						{check.detail && (
							<code className="pc-settings-system-check__detail">{check.detail}</code>
						)}
						{check.section && (
							<Button
								className="pc-settings-system-check__action"
								onClick={() => onSelectSection(check.section)}
								type="button"
								variant="link"
							>
								{__('Review setting', 'powered-cache')}
							</Button>
						)}
					</div>
				))}
			</div>
		</section>
	);
};

const SetupGuidePanel = ({ onSelectSection = () => {}, profile = {} }) => {
	const recommendations = Array.isArray(profile.recommendations) ? profile.recommendations : [];
	const detected = Array.isArray(profile.detected) ? profile.detected : [];

	if (!recommendations.length) {
		return null;
	}

	const detectedLabels = detected
		.map((item) => item.label)
		.filter(Boolean)
		.slice(0, 4);

	return (
		<section className="pc-settings-setup-guide">
			<div className="pc-settings-setup-guide__intro">
				<span className="pc-settings-badge">
					{__('Recommended setup', 'powered-cache')}
				</span>
				<h2>{__('Suggested setup path', 'powered-cache')}</h2>
				<p>
					{__(
						'Powered Cache detected site signals and highlighted the next settings worth reviewing.',
						'powered-cache',
					)}
				</p>
				{!!detectedLabels.length && (
					<div
						className="pc-settings-setup-guide__signals"
						aria-label={__('Detected site signals', 'powered-cache')}
					>
						{detectedLabels.map((label) => (
							<span key={label}>{label}</span>
						))}
					</div>
				)}
			</div>
			<div className="pc-settings-setup-guide__items">
				{recommendations.map((recommendation) => (
					<div
						className={`pc-settings-setup-step ${
							recommendation.priority === 'high'
								? 'pc-settings-setup-step--priority'
								: ''
						}`}
						key={recommendation.key}
					>
						<div>
							<div className="pc-settings-setup-step__title">
								<strong>{recommendation.label}</strong>
								{recommendation.priority === 'high' && (
									<span className="pc-settings-setup-step__priority">
										{__('Priority', 'powered-cache')}
									</span>
								)}
							</div>
							<p>{recommendation.message}</p>
						</div>
						{recommendation.section && (
							<Button
								onClick={() => onSelectSection(recommendation.section)}
								type="button"
								variant={
									recommendation.priority === 'high' ? 'primary' : 'secondary'
								}
							>
								{__('Review', 'powered-cache')}
							</Button>
						)}
					</div>
				))}
			</div>
		</section>
	);
};

const RecommendedSetupPanel = ({ disabled = false, onApply = () => {}, profile = {} }) => {
	const detectedLabels = (Array.isArray(profile.detected) ? profile.detected : [])
		.map((item) => item.label)
		.filter(Boolean)
		.slice(0, 3);
	const buttonLabel = disabled
		? __('Applying...', 'powered-cache')
		: __('Apply Recommended Settings', 'powered-cache');

	return (
		<section className="pc-settings-recommended-setup">
			<div>
				<span className="pc-settings-badge">{__('Quick setup', 'powered-cache')}</span>
				<h2>{__('Apply recommended settings', 'powered-cache')}</h2>
				<p>
					{__(
						'Start with safe settings chosen for this site. You can change them anytime.',
						'powered-cache',
					)}
				</p>
				{!!detectedLabels.length && (
					<p className="pc-settings-recommended-setup__context">
						{sprintf(
							/* translators: %s: detected site signals. */
							__('Recommended for this site: %s.', 'powered-cache'),
							detectedLabels.join(', '),
						)}
					</p>
				)}
			</div>
			<Button disabled={disabled} onClick={onApply} type="button" variant="primary">
				{buttonLabel}
			</Button>
		</section>
	);
};

const metricValue = (value, fallback = __('Not available', 'powered-cache')) => {
	if (value === null || value === undefined || value === '') {
		return fallback;
	}

	return value;
};

const formatBytes = (value, fallback = __('Not available', 'powered-cache')) => {
	const bytes = Number(value || 0);

	if (!bytes) {
		return fallback;
	}

	if (bytes < 1024) {
		return sprintf(
			/* translators: %d: byte count. */
			__('%d B', 'powered-cache'),
			bytes,
		);
	}

	if (bytes < 1024 * 1024) {
		return sprintf(
			/* translators: %s: kilobyte count. */
			__('%s KB', 'powered-cache'),
			(bytes / 1024).toFixed(1),
		);
	}

	return sprintf(
		/* translators: %s: megabyte count. */
		__('%s MB', 'powered-cache'),
		(bytes / 1024 / 1024).toFixed(1),
	);
};

const queueMetricValue = (service) => {
	const value = metricValue(service.queueCount, 0);

	return service.queueCapped ? `${value}+` : value;
};

const cssCompatibilityRuleCount = (compatibility = {}) => {
	const counts = compatibility.counts || {};
	const ruleKeys = [
		'ucssSafelist',
		'ucssExcludedFiles',
		'criticalCssExcludedFiles',
		'disabledServices',
	];

	return ruleKeys.reduce((total, key) => total + Number(counts[key] || 0), 0);
};

const cssCompatibilitySourceSummary = (compatibility = {}) => {
	const sources = (compatibility.sources || []).filter((source) => !source.userDisabled);
	const labels = sources
		.map((source) => source.label)
		.filter(Boolean)
		.slice(0, 3);

	if (!labels.length) {
		return '';
	}

	const remaining = Math.max(0, sources.length - labels.length);

	return remaining
		? sprintf(
				/* translators: 1: comma-separated labels, 2: remaining label count. */
				__('%1$s, and %2$d more', 'powered-cache'),
				labels.join(', '),
				remaining,
			)
		: labels.join(', ');
};

const compactLabelList = (labels = [], limit = 3) => {
	const visible = labels.filter(Boolean).slice(0, limit);

	if (!visible.length) {
		return '';
	}

	const remaining = Math.max(0, labels.length - visible.length);

	return remaining
		? sprintf(
				/* translators: 1: comma-separated labels, 2: remaining label count. */
				__('%1$s, and %2$d more', 'powered-cache'),
				visible.join(', '),
				remaining,
			)
		: visible.join(', ');
};

const cssServiceCompatibilityMessage = (serviceCompatibility = {}) => {
	const ruleCount = Number(serviceCompatibility.ruleCount || 0);
	const sources = serviceCompatibility.sources || [];
	const sourceSummary = compactLabelList(sources);

	if (!ruleCount || !sourceSummary) {
		return '';
	}

	return sprintf(
		/* translators: 1: rule count, 2: source summary. */
		__('%1$d compatibility rule(s) active from %2$s.', 'powered-cache'),
		ruleCount,
		sourceSummary,
	);
};

const cssCompatibilityServiceItems = (compatibility = {}) =>
	Object.entries(compatibility.services || {})
		.map(([serviceKey, service]) => {
			const ruleCount = Number(service.ruleCount || 0);

			if (!ruleCount && !service.disabled) {
				return null;
			}

			const disabledBy = compactLabelList(service.disabledBy || [], 2);
			let value = sprintf(
				/* translators: %d: compatibility rule count. */
				_n('%d rule', '%d rules', ruleCount, 'powered-cache'),
				ruleCount,
			);

			if (service.disabled) {
				value = disabledBy
					? sprintf(
							/* translators: %s: compatibility source labels. */
							__('Paused by %s', 'powered-cache'),
							disabledBy,
						)
					: __('Paused automatically', 'powered-cache');
			}

			return {
				key: serviceKey,
				label: service.label || labelFromKey(serviceKey),
				state: service.disabled ? 'paused' : 'active',
				value,
			};
		})
		.filter(Boolean);

const AppliedSafeguardsPanel = ({
	compatibility = {},
	onToggleSource = null,
	updatingSource = '',
}) => {
	const ruleCount = cssCompatibilityRuleCount(compatibility);
	const sources = compatibility.sources || [];
	const activeSources = sources.filter((source) => !source.userDisabled);
	const sourceCount = activeSources.length;

	if (!ruleCount && !sources.length) {
		return null;
	}

	const sourceSummary = cssCompatibilitySourceSummary(compatibility);
	const serviceItems = cssCompatibilityServiceItems(compatibility);

	return (
		<div
			className="pc-settings-safeguards"
			aria-label={__('Applied safeguards', 'powered-cache')}
		>
			<div className="pc-settings-safeguards__copy">
				<span className="pc-settings-badge">
					{__('Applied safeguards', 'powered-cache')}
				</span>
				<strong>
					{__('Automatic compatibility protections are active', 'powered-cache')}
				</strong>
				<p>
					{__(
						'Built-in and detected rules are applied in the background to protect dynamic layouts, forms, checkout, and consent UI. No extra setup is required.',
						'powered-cache',
					)}
				</p>
				{sourceSummary && (
					<span className="pc-settings-safeguards__sources">
						{sprintf(
							/* translators: 1: compatibility rule count, 2: active source count, 3: compatibility source labels. */
							__('%1$d rules from %2$d source(s): %3$s', 'powered-cache'),
							ruleCount,
							sourceCount,
							sourceSummary,
						)}
					</span>
				)}
				{!!sources.length && (
					<div className="pc-settings-safeguards__source-actions">
						{sources.map((source) => {
							const canToggle = source.canDisable && onToggleSource;
							const isUpdating = updatingSource === source.key;

							return (
								<span
									className={`pc-settings-safeguards__source ${
										source.userDisabled
											? 'pc-settings-safeguards__source--disabled'
											: ''
									}`}
									key={source.key || `${source.type}-${source.id}`}
								>
									<span>{source.label}</span>
									{source.userDisabled && (
										<strong>{__('Paused', 'powered-cache')}</strong>
									)}
									{canToggle && (
										<Button
											disabled={isUpdating}
											isBusy={isUpdating}
											onClick={() => {
												onToggleSource(source, !source.userDisabled);
											}}
											type="button"
											variant="link"
										>
											{source.userDisabled
												? __('Resume', 'powered-cache')
												: __('Pause', 'powered-cache')}
										</Button>
									)}
								</span>
							);
						})}
					</div>
				)}
			</div>
			{!!serviceItems.length && (
				<div className="pc-settings-safeguards__items">
					{serviceItems.map((item) => (
						<span
							className={`pc-settings-safeguards__item pc-settings-safeguards__item--${item.state}`}
							key={item.key}
						>
							<span>{item.label}</span>
							<strong>{item.value}</strong>
						</span>
					))}
				</div>
			)}
		</div>
	);
};

const formatTimestamp = (timestamp) => {
	const value = parseInt(timestamp, 10);

	if (!value) {
		return __('Not run yet', 'powered-cache');
	}

	return new Date(value * 1000).toLocaleString();
};

const ImageDeliveryPanel = ({ imageDelivery = {} }) => {
	const domain = imageDelivery.domain || 'https://img.poweredcache.net';
	const preferredFormat = imageDelivery.preferredFormat
		? imageDelivery.preferredFormat.toUpperCase()
		: __('Auto', 'powered-cache');

	return (
		<section
			className={`pc-settings-delivery-card pc-settings-delivery-card--${
				imageDelivery.enabled ? 'enabled' : 'idle'
			}`}
		>
			<div className="pc-settings-delivery-card__header">
				<div>
					<div className="pc-settings-delivery-card__heading">
						<span className="pc-settings-badge">
							{__('Premium delivery', 'powered-cache')}
						</span>
					</div>
					<h3>{__('Image Delivery', 'powered-cache')}</h3>
					<p>
						{__(
							'Serve optimized WebP/AVIF images through the Powered Cache delivery network while keeping the workflow inside your existing media settings.',
							'powered-cache',
						)}
					</p>
				</div>
				<div className="pc-settings-delivery-card__actions">
					<span
						className={`pc-settings-status-pill pc-settings-status-pill--${
							imageDelivery.enabled ? 'enabled' : 'idle'
						}`}
					>
						{imageDelivery.enabled
							? __('Delivering optimized images', 'powered-cache')
							: __('Ready to enable', 'powered-cache')}
					</span>
					{imageDelivery.enabled && imageDelivery.purgeUrl && (
						<Button href={imageDelivery.purgeUrl} variant="secondary">
							{__('Purge Image Cache', 'powered-cache')}
						</Button>
					)}
				</div>
			</div>
			<div className="pc-settings-delivery-card__details">
				<div>
					<span>{__('Service', 'powered-cache')}</span>
					<strong>
						{imageDelivery.enabled
							? __('Enabled', 'powered-cache')
							: __('Disabled', 'powered-cache')}
					</strong>
					<p>
						{imageDelivery.enabled
							? __(
									'Image requests are routed through the optimizer.',
									'powered-cache',
								)
							: __(
									'Enable image optimization below when the site is ready.',
									'powered-cache',
								)}
					</p>
				</div>
				<div>
					<span>{__('Delivery Domain', 'powered-cache')}</span>
					<strong>{domain.replace(/^https?:\/\//, '')}</strong>
					<p>{__('Managed delivery endpoint for optimized images.', 'powered-cache')}</p>
				</div>
				<div>
					<span>{__('Preferred Format', 'powered-cache')}</span>
					<strong>{preferredFormat}</strong>
					<p>
						{__(
							'The best supported output format is selected automatically.',
							'powered-cache',
						)}
					</p>
				</div>
			</div>
		</section>
	);
};

const CssOptimizationPanel = ({
	cssOptimization = {},
	docsUrl = '#',
	generatingService = '',
	onGenerate = null,
	onToggleCompatibilitySource = null,
	settings = {},
	updatingCompatibilitySource = '',
}) => {
	const services = Object.entries(cssOptimization.services || {}).filter(
		([, service]) => !service.setting || Boolean(settings[service.setting]),
	);

	if (!services.length) {
		return null;
	}

	const canGenerate = Boolean(cssOptimization.generatePath && onGenerate);
	const compatibility = cssOptimization.compatibility || {};
	const stateLabel = {
		good: __('Healthy', 'powered-cache'),
		processing: __('Processing', 'powered-cache'),
		warning: __('Needs attention', 'powered-cache'),
		unavailable: __('Unavailable', 'powered-cache'),
		idle: __('Waiting for first run', 'powered-cache'),
	};

	return (
		<section className="pc-settings-service-health">
			<div className="pc-settings-service-health__header">
				<div>
					<span className="pc-settings-badge">
						{__('Optimization services', 'powered-cache')}
					</span>
					<h3>{__('CSS Optimization Status', 'powered-cache')}</h3>
					<p>
						{__(
							'Track the latest Critical CSS and Used CSS generation results without storing page HTML or CSS payloads.',
							'powered-cache',
						)}
					</p>
				</div>
				<Button href={docsUrl} target="_blank" variant="secondary">
					{__('Troubleshooting', 'powered-cache')}
				</Button>
			</div>
			<AppliedSafeguardsPanel
				compatibility={compatibility}
				onToggleSource={onToggleCompatibilitySource}
				updatingSource={updatingCompatibilitySource}
			/>
			<div className="pc-settings-service-health__grid">
				{services.map(([serviceKey, service]) => {
					const serviceState =
						service.available === false ? 'unavailable' : service.state || 'idle';
					const settingEnabled = service.setting
						? Boolean(settings[service.setting])
						: true;
					const isGenerateDisabled =
						!canGenerate ||
						service.available === false ||
						service.enabled === false ||
						!settingEnabled ||
						serviceState === 'processing' ||
						Number(service.queueCount || 0) > 0 ||
						generatingService === serviceKey;
					const queueMessage =
						service.queueCount > 0
							? sprintf(
									/* translators: 1: pending queue count, 2: running queue count. */
									__(
										'%1$d queued item(s), %2$d currently running.',
										'powered-cache',
									),
									Number(service.pendingCount || 0),
									Number(service.runningCount || 0),
								)
							: '';
					const serviceMessage =
						service.unavailableMessage ||
						(service.enabled === false || !settingEnabled
							? service.disabledMessage ||
								__(
									'Enable and save the related setting before regenerating.',
									'powered-cache',
								)
							: queueMessage || service.lastMessage);
					const serviceCompatibility =
						service.compatibility ||
						(cssOptimization.compatibility &&
							cssOptimization.compatibility.services &&
							cssOptimization.compatibility.services[serviceKey]) ||
						{};
					const serviceCompatibilityMessage =
						cssServiceCompatibilityMessage(serviceCompatibility);
					let generateLabel = __('Regenerate', 'powered-cache');

					if (serviceState === 'processing' || Number(service.queueCount || 0) > 0) {
						generateLabel = __('Generating', 'powered-cache');
					} else if (serviceState === 'warning' || service.isStale) {
						generateLabel = __('Retry generation', 'powered-cache');
					}

					return (
						<div
							className={`pc-settings-service-card pc-settings-service-card--${serviceState}`}
							key={serviceKey}
						>
							<div className="pc-settings-service-card__title">
								<strong>{service.label || labelFromKey(serviceKey)}</strong>
								<span
									className={`pc-settings-status-pill pc-settings-status-pill--${serviceState}`}
								>
									{stateLabel[serviceState] || stateLabel.idle}
								</span>
							</div>
							<dl>
								<div>
									<dt>{__('Last run', 'powered-cache')}</dt>
									<dd>{formatTimestamp(service.lastRun)}</dd>
								</div>
								<div>
									<dt>{__('Successful runs', 'powered-cache')}</dt>
									<dd>{metricValue(service.successCount, 0)}</dd>
								</div>
								<div>
									<dt>{__('Errors', 'powered-cache')}</dt>
									<dd>{metricValue(service.errorCount, 0)}</dd>
								</div>
								<div>
									<dt>{__('Queued', 'powered-cache')}</dt>
									<dd>{queueMetricValue(service)}</dd>
								</div>
								<div>
									<dt>{__('HTTP', 'powered-cache')}</dt>
									<dd>
										{metricValue(
											Number(service.lastHttpStatus || 0)
												? service.lastHttpStatus
												: '',
										)}
									</dd>
								</div>
								<div>
									<dt>{__('CSS size', 'powered-cache')}</dt>
									<dd>{formatBytes(service.lastOutputBytes)}</dd>
								</div>
							</dl>
							{serviceMessage && (
								<p className="pc-settings-service-card__message">
									{serviceMessage}
								</p>
							)}
							{serviceCompatibilityMessage && (
								<p className="pc-settings-service-card__compatibility">
									{serviceCompatibilityMessage}
								</p>
							)}
							{service.lastUrl && (
								<p className="pc-settings-service-card__url">{service.lastUrl}</p>
							)}
							<div className="pc-settings-service-card__actions">
								<Button
									disabled={isGenerateDisabled}
									isBusy={generatingService === serviceKey}
									onClick={(event) => {
										event.preventDefault();

										if (!isGenerateDisabled) {
											onGenerate(serviceKey, service);
										}
									}}
									type="button"
									variant="secondary"
								>
									{generateLabel}
								</Button>
							</div>
						</div>
					);
				})}
			</div>
		</section>
	);
};

const validationIssues = (validation) =>
	validation && Array.isArray(validation.issues) ? validation.issues : [];

const validationIssueCount = (validation) => validationIssues(validation).length;

const issuesByKey = (validation) =>
	validationIssues(validation).reduce((groups, issue) => {
		if (!groups[issue.key]) {
			groups[issue.key] = [];
		}

		groups[issue.key].push(issue);

		return groups;
	}, {});

const ValidationIssueList = ({ issues = [] }) => {
	if (!issues.length) {
		return null;
	}

	return (
		<div className="pc-settings-field__issues">
			{issues.map((issue) => (
				<p
					className={`pc-settings-field__issue pc-settings-field__issue--${issue.severity}`}
					key={`${issue.key}-${issue.code}`}
				>
					{issue.message}
				</p>
			))}
		</div>
	);
};

// Matches SettingsValidator::ACTION_REGENERATE_CONFIGURATION.
const REGENERATE_CONFIGURATION_ACTION = 'regenerate_configuration';

// Rewrites WP_CACHE in wp-config.php, advanced-cache.php and object-cache.php from the
// saved settings. Settings are not changed, so this works without pending changes.
const RegenerateConfigurationForm = ({ variant = 'secondary' }) => (
	<form action={appConfig.settingsFormUrl || window.location.href} method="post">
		<input
			name="powered_cache_settings_nonce"
			type="hidden"
			value={appConfig.settingsNonce || ''}
		/>
		<Button
			name="powered_cache_form_action"
			type="submit"
			value={REGENERATE_CONFIGURATION_ACTION}
			variant={variant}
		>
			{__('Fix configuration', 'powered-cache')}
		</Button>
	</form>
);

const ValidationSummary = ({ fields = {}, onSelectSection = () => {}, validation }) => {
	const totalIssues = validationIssueCount(validation);

	if (!totalIssues) {
		return null;
	}

	const issues = validationIssues(validation);
	const visibleIssues = issues.slice(0, 4);
	const canRegenerateConfiguration = issues.some(
		(issue) => issue.action === REGENERATE_CONFIGURATION_ACTION,
	);
	const remainingIssues = totalIssues - visibleIssues.length;
	const counts = validation.counts || {};
	const errors = counts.error || 0;
	const warnings = counts.warning || 0;
	let status = 'info';

	if (errors) {
		status = 'error';
	} else if (warnings) {
		status = 'warning';
	}

	const message = errors
		? sprintf(
				/* translators: %d: number of settings requiring attention. */
				_n(
					'%d setting needs attention before it can be used reliably.',
					'%d settings need attention before they can be used reliably.',
					errors,
					'powered-cache',
				),
				errors,
			)
		: sprintf(
				/* translators: %d: number of settings with notes. */
				_n(
					'%d setting has a note.',
					'%d settings have notes.',
					totalIssues,
					'powered-cache',
				),
				totalIssues,
			);

	return (
		<div className="pc-settings-validation-summary">
			<Notice status={status} isDismissible={false}>
				<strong>{__('Settings check', 'powered-cache')}</strong>
				<span>{message}</span>
				<ul className="pc-settings-validation-summary__issues">
					{visibleIssues.map((issue) => {
						const field = fields[issue.key] || {};
						const label = field.label || labelFromKey(issue.key || issue.code);

						return (
							<li
								className={`pc-settings-validation-summary__issue pc-settings-validation-summary__issue--${issue.severity}`}
								key={`${issue.key}-${issue.code}`}
							>
								{field.section ? (
									<button
										className="pc-settings-validation-summary__action"
										onClick={() => onSelectSection(field.section)}
										type="button"
									>
										{label}
									</button>
								) : (
									<strong>{label}</strong>
								)}
								<span>{issue.message}</span>
							</li>
						);
					})}
					{!!remainingIssues && (
						<li className="pc-settings-validation-summary__more">
							{sprintf(
								/* translators: %d: number of settings. */
								__(
									'%d more checks are shown next to their settings.',
									'powered-cache',
								),
								remainingIssues,
							)}
						</li>
					)}
				</ul>
				{canRegenerateConfiguration && (
					<div className="pc-settings-validation-summary__fix">
						<RegenerateConfigurationForm variant="primary" />
					</div>
				)}
			</Notice>
		</div>
	);
};

const LockedControlPreview = ({ field }) => {
	const previewValue = displayValue(field.default, field);
	const controlProps = {
		disabled: true,
	};
	let control;

	switch (field.control) {
		case 'toggle':
			control = (
				<ToggleControl
					{...controlProps}
					checked={!!field.default}
					label={toggleLabel(field)}
					onChange={noop}
				/>
			);
			break;
		case 'select':
			control = (
				<SelectControl
					{...controlProps}
					label={field.label}
					onChange={noop}
					options={selectOptions(field)}
					value={previewValue}
				/>
			);
			break;
		case 'textarea':
		case 'list':
			control = (
				<TextareaControl
					{...controlProps}
					label={field.label}
					onChange={noop}
					placeholder={field.placeholder || ''}
					value={previewValue}
				/>
			);
			break;
		case 'duration': {
			const duration = getDurationParts(field.default);

			control = (
				<div className="pc-settings-duration-control">
					<TextControl
						{...controlProps}
						label={field.label}
						min="0"
						onChange={noop}
						type="number"
						value={String(duration.amount)}
					/>
					<SelectControl
						{...controlProps}
						label={__('Unit', 'powered-cache')}
						onChange={noop}
						options={durationUnits.map((durationUnit) => ({
							label: durationUnit.label,
							value: durationUnit.value,
						}))}
						value={duration.unit}
					/>
				</div>
			);
			break;
		}
		case 'number':
			control = (
				<TextControl
					{...controlProps}
					label={field.label}
					onChange={noop}
					type="number"
					value={previewValue}
				/>
			);
			break;
		case 'text':
		default:
			control = (
				<TextControl
					{...controlProps}
					label={field.label}
					onChange={noop}
					value={previewValue}
				/>
			);
			break;
	}

	return (
		<div className="pc-settings-locked-control">
			<div className="pc-settings-locked-control__preview">{control}</div>
			<div className="pc-settings-locked-control__overlay">
				<div className="pc-settings-locked-control__panel">
					<span className="pc-settings-locked-control__badge">
						{__('Available in Premium', 'powered-cache')}
					</span>
					<strong>{upgradeLabel(field)}</strong>
					<p>
						{__(
							'Upgrade to enable this control and the full Premium optimization toolkit.',
							'powered-cache',
						)}
					</p>
					<Button
						href={appConfig.upgradeUrl || 'https://poweredcache.com/pricing/'}
						rel="noopener noreferrer"
						target="_blank"
						variant="primary"
					>
						{field.upgrade ? field.upgrade.label : __('Upgrade', 'powered-cache')}
					</Button>
				</div>
			</div>
		</div>
	);
};

const LockedField = ({ field, issues = [] }) => (
	<div className="pc-settings-field pc-settings-field--locked" aria-label={field.label}>
		<div className="pc-settings-field__main">
			<div className="pc-settings-field__heading">
				<span className="pc-settings-field__label">{field.label}</span>
				<span className="pc-settings-badge">{__('Premium', 'powered-cache')}</span>
			</div>
			<FieldDescription field={field} />
			{field.upgrade && field.upgrade.description && (
				<p className="pc-settings-field__upgrade">{field.upgrade.description}</p>
			)}
			<ValidationIssueList issues={issues} />
		</div>
		<div className="pc-settings-field__control">
			<LockedControlPreview field={field} />
		</div>
	</div>
);

const CdnHostnamesControl = ({ disabled, field, settings, onChange }) => {
	const zoneKey = field.zone_key || 'cdn_zone';
	const hostnames = asArray(settings[field.key]);
	const zones = asArray(settings[zoneKey]);
	const zoneOptions = Object.entries(
		field.zone_options || {
			all: __('All files', 'powered-cache'),
			image: __('Images', 'powered-cache'),
			js: __('JavaScript', 'powered-cache'),
			css: __('CSS', 'powered-cache'),
		},
	);
	const rowCount = Math.max(hostnames.length, zones.length, 1);
	const rows = [];

	for (let index = 0; index < rowCount; index++) {
		rows.push({
			id: `${field.key}-${index}`,
			hostname: hostnames[index] || '',
			zone: zones[index] || 'all',
		});
	}

	const updateRows = (nextRows) => {
		const normalizedRows = nextRows.length ? nextRows : [{ hostname: '', zone: 'all' }];

		onChange(
			field.key,
			normalizedRows.map((row) => row.hostname),
		);
		onChange(
			zoneKey,
			normalizedRows.map((row) => row.zone || 'all'),
		);
	};

	const updateRow = (index, key, nextValue) => {
		updateRows(
			rows.map((row, rowIndex) => (rowIndex === index ? { ...row, [key]: nextValue } : row)),
		);
	};

	return (
		<div className="pc-settings-cdn-routes">
			<div className="pc-settings-cdn-routes__header" aria-hidden="true">
				<span>{__('Hostname', 'powered-cache')}</span>
				<span>{__('Applies to', 'powered-cache')}</span>
			</div>
			<div className="pc-settings-cdn-routes__rows">
				{rows.map((row, index) => (
					<div className="pc-settings-cdn-route" key={row.id}>
						<input
							aria-label={sprintf(
								/* translators: %d: CDN route number. */
								__('CDN hostname %d', 'powered-cache'),
								index + 1,
							)}
							className="components-text-control__input pc-settings-cdn-route__hostname"
							disabled={disabled}
							onChange={(event) => {
								updateRow(index, 'hostname', event.target.value);
							}}
							placeholder="cdn.example.com"
							type="text"
							value={row.hostname}
						/>
						<select
							aria-label={sprintf(
								/* translators: %d: CDN route number. */
								__('CDN scope %d', 'powered-cache'),
								index + 1,
							)}
							className="components-select-control__input pc-settings-cdn-route__zone"
							disabled={disabled}
							onChange={(event) => {
								updateRow(index, 'zone', event.target.value);
							}}
							value={row.zone}
						>
							{zoneOptions.map(([value, label]) => (
								<option key={value} value={value}>
									{label}
								</option>
							))}
						</select>
						<Button
							disabled={disabled || rows.length < 2}
							isDestructive
							onClick={() => {
								updateRows([...rows.slice(0, index), ...rows.slice(index + 1)]);
							}}
							variant="secondary"
						>
							{__('Remove', 'powered-cache')}
						</Button>
					</div>
				))}
			</div>
			<Button
				disabled={disabled}
				onClick={() => {
					updateRows([...rows, { hostname: '', zone: 'all' }]);
				}}
				variant="secondary"
			>
				{__('Add Hostname', 'powered-cache')}
			</Button>
		</div>
	);
};

const SettingsField = ({ field, issues = [], sensitiveSettings = {}, settings, onChange }) => {
	if (field.control === 'hidden') {
		return null;
	}

	if (!fieldVisible(field, settings)) {
		return null;
	}

	const isLocked = !!field.locked || (field.premium && !appConfig.isPremium);
	const isDependencyMet = (field.dependencies || []).every(
		(dependency) => !!settings[dependency],
	);
	const value = settings[field.key];
	const fieldId = `powered-cache-setting-${field.key}`;
	const descriptionId = `${fieldId}-description`;
	const sensitiveStatusId = `${fieldId}-saved-status`;
	const hasSavedSensitiveValue = field.sensitive && !!sensitiveSettings[field.key];
	const isSensitiveValueMarkedForClear = field.sensitive && value === null;
	const hasSensitiveReplacement =
		field.sensitive && typeof value === 'string' && value.length > 0;
	let sensitiveStatus = '';

	if (hasSavedSensitiveValue) {
		if (isSensitiveValueMarkedForClear) {
			sensitiveStatus = __('The saved value will be cleared when you save.', 'powered-cache');
		} else if (hasSensitiveReplacement) {
			sensitiveStatus = __(
				'A new value will replace the saved value when you save.',
				'powered-cache',
			);
		} else {
			sensitiveStatus = __(
				'Saved value. It is hidden and will remain unchanged unless you replace or clear it.',
				'powered-cache',
			);
		}
	}

	if (isLocked) {
		return <LockedField field={field} issues={issues} />;
	}

	const updateValue = (nextValue) => {
		onChange(field.key, normalizeControlValue(nextValue, field));
	};

	const controlProps = {
		disabled: !isDependencyMet,
	};

	let control;

	switch (field.control) {
		case 'toggle':
			control = (
				<ToggleControl
					{...controlProps}
					aria-describedby={descriptionId}
					checked={!!value}
					label={toggleLabel(field)}
					onChange={updateValue}
				/>
			);
			break;
		case 'select':
			control = (
				<SelectControl
					{...controlProps}
					aria-describedby={descriptionId}
					label={field.label}
					onChange={updateValue}
					options={selectOptions(field)}
					value={displayValue(value, field)}
				/>
			);
			break;
		case 'textarea':
		case 'list':
			control = (
				<TextareaControl
					{...controlProps}
					aria-describedby={descriptionId}
					label={field.label}
					onChange={updateValue}
					placeholder={field.placeholder || ''}
					value={displayValue(value, field)}
				/>
			);
			break;
		case 'duration': {
			const duration = getDurationParts(value);
			const amountId = `${fieldId}-amount`;
			const unitId = `${fieldId}-unit`;

			control = (
				<div className="pc-settings-duration-control">
					<div className="pc-settings-duration-control__field">
						<label className="pc-settings-duration-control__label" htmlFor={amountId}>
							{field.label}
						</label>
						<input
							{...controlProps}
							aria-describedby={descriptionId}
							className="pc-settings-duration-control__input"
							id={amountId}
							min="0"
							onChange={(event) => {
								updateValue(durationToMinutes(event.target.value, duration.unit));
							}}
							type="number"
							value={String(duration.amount)}
						/>
					</div>
					<div className="pc-settings-duration-control__field">
						<label className="pc-settings-duration-control__label" htmlFor={unitId}>
							{__('Unit', 'powered-cache')}
						</label>
						<select
							{...controlProps}
							className="pc-settings-duration-control__input"
							id={unitId}
							onChange={(event) => {
								updateValue(durationToMinutes(duration.amount, event.target.value));
							}}
							value={duration.unit}
						>
							{durationUnits.map((durationUnit) => (
								<option key={durationUnit.value} value={durationUnit.value}>
									{durationUnit.label}
								</option>
							))}
						</select>
					</div>
				</div>
			);
			break;
		}
		case 'cdn_zones':
			control = (
				<CdnHostnamesControl
					disabled={!isDependencyMet}
					field={field}
					onChange={onChange}
					settings={settings}
				/>
			);
			break;
		case 'number':
			control = (
				<TextControl
					{...controlProps}
					aria-describedby={descriptionId}
					label={field.label}
					max={undefined === field.max ? undefined : String(field.max)}
					min={undefined === field.min ? undefined : String(field.min)}
					onChange={updateValue}
					type="number"
					value={displayValue(value, field)}
				/>
			);
			break;
		case 'text':
		default:
			control = field.sensitive ? (
				<div className="pc-settings-sensitive-control">
					<TextControl
						{...controlProps}
						aria-describedby={
							sensitiveStatus
								? `${descriptionId} ${sensitiveStatusId}`
								: descriptionId
						}
						autoComplete="off"
						label={field.label}
						onChange={updateValue}
						placeholder={
							hasSavedSensitiveValue && !isSensitiveValueMarkedForClear
								? __('Enter a new value to replace it', 'powered-cache')
								: field.placeholder || ''
						}
						type={field.input_type || 'text'}
						value={displayValue(value, field)}
					/>
					{sensitiveStatus && (
						<p
							className={`pc-settings-sensitive-control__status${
								isSensitiveValueMarkedForClear
									? ' pc-settings-sensitive-control__status--warning'
									: ''
							}`}
							id={sensitiveStatusId}
						>
							{sensitiveStatus}
						</p>
					)}
					{hasSavedSensitiveValue && (
						<Button
							disabled={!isDependencyMet}
							onClick={() =>
								onChange(field.key, isSensitiveValueMarkedForClear ? '' : null)
							}
							type="button"
							variant="link"
						>
							{isSensitiveValueMarkedForClear
								? __('Keep saved value', 'powered-cache')
								: __('Clear saved value', 'powered-cache')}
						</Button>
					)}
				</div>
			) : (
				<TextControl
					{...controlProps}
					aria-describedby={descriptionId}
					label={field.label}
					onChange={updateValue}
					type={field.input_type || 'text'}
					value={displayValue(value, field)}
				/>
			);
			break;
	}

	return (
		<div className="pc-settings-field">
			<div className="pc-settings-field__main">
				<span className="pc-settings-field__label">{field.label}</span>
				<FieldDescription field={field} id={descriptionId} />
				{!isDependencyMet && (
					<p className="pc-settings-field__dependency">
						{__('Enable the parent setting to edit this option.', 'powered-cache')}
					</p>
				)}
				<ValidationIssueList issues={issues} />
			</div>
			<div className="pc-settings-field__control">{control}</div>
		</div>
	);
};

const SettingsGroup = ({
	groupName,
	fields,
	issuesBySetting,
	sensitiveSettings,
	settings,
	onChange,
}) => (
	<div className="pc-settings-group">
		<h3>{groupName}</h3>
		<div className="pc-settings-group__body">
			{fields.map((field) => (
				<SettingsField
					field={field}
					issues={issuesBySetting[field.key] || []}
					key={field.key}
					onChange={onChange}
					sensitiveSettings={sensitiveSettings}
					settings={settings}
				/>
			))}
		</div>
	</div>
);

const SettingsSection = ({
	sectionKey,
	section,
	fields,
	footer = null,
	issuesBySetting = {},
	sensitiveSettings,
	settings,
	onChange,
}) => {
	const visibleFields = fields.filter(
		(field) => field.control !== 'hidden' && fieldVisible(field, settings),
	);
	const groups = visibleFields.reduce((fieldGroups, field) => {
		const groupName = field.group || section.label;

		if (!fieldGroups[groupName]) {
			fieldGroups[groupName] = [];
		}

		fieldGroups[groupName].push(field);

		return fieldGroups;
	}, {});

	const premiumCount = visibleFields.filter((field) => field.premium).length;
	const issueCount = visibleFields.reduce(
		(count, field) => count + (issuesBySetting[field.key] || []).length,
		0,
	);

	return (
		<section id={`pc-settings-section-${sectionKey}`} className="pc-settings-section">
			<div className="pc-settings-section__header">
				<div>
					<h2>{section.label}</h2>
					{section.description && <p>{section.description}</p>}
				</div>
				<div
					className="pc-settings-section__meta"
					aria-label={__('Section summary', 'powered-cache')}
				>
					<span>
						{visibleFields.length} {__('settings', 'powered-cache')}
					</span>
					{!!premiumCount && (
						<span>
							{premiumCount} {__('Premium', 'powered-cache')}
						</span>
					)}
					{!!issueCount && (
						<span>
							{issueCount} {__('checks', 'powered-cache')}
						</span>
					)}
				</div>
			</div>
			<div className="pc-settings-section__body">
				{Object.entries(groups).map(([groupName, groupFields]) => (
					<SettingsGroup
						fields={groupFields}
						groupName={groupName}
						issuesBySetting={issuesBySetting}
						key={groupName}
						onChange={onChange}
						sensitiveSettings={sensitiveSettings}
						settings={settings}
					/>
				))}
			</div>
			{footer}
		</section>
	);
};

const LicenseSection = ({ section, premiumInfo }) => {
	const licenseForm = premiumInfo.licenseForm || {};
	const actionValue = licenseForm.licenseActive ? 'deactivate_license' : 'activate_license';

	return (
		<section id="pc-settings-section-license" className="pc-settings-section">
			<div className="pc-settings-section__header">
				<div>
					<h2>{section.label || __('License', 'powered-cache')}</h2>
					<p>
						{section.description ||
							__('Manage Premium license activation for this site.', 'powered-cache')}
					</p>
				</div>
				<div
					className="pc-settings-section__meta"
					aria-label={__('License summary', 'powered-cache')}
				>
					<span>
						{licenseForm.licenseActive
							? __('Active', 'powered-cache')
							: __('Inactive', 'powered-cache')}
					</span>
				</div>
			</div>
			<div className="pc-settings-section__body">
				<div className="pc-settings-group">
					<h3>{__('Activation', 'powered-cache')}</h3>
					<div className="pc-settings-group__body">
						<form
							action={licenseForm.actionUrl || window.location.href}
							className="pc-settings-license-form"
							method="post"
						>
							<input
								name="powered_cache_settings_nonce"
								type="hidden"
								value={licenseForm.nonce || ''}
							/>
							<div className="pc-settings-field">
								<div className="pc-settings-field__main">
									<span className="pc-settings-field__label">
										{__('License Key', 'powered-cache')}
									</span>
									<p
										className="pc-settings-field__description"
										id="powered-cache-license-description"
									>
										{licenseForm.message ||
											premiumInfo.licenseMessage ||
											__(
												'Enter your Premium license key to receive updates and unlock licensed services.',
												'powered-cache',
											)}
									</p>
								</div>
								<div className="pc-settings-field__control">
									<TextControl
										aria-describedby="powered-cache-license-description"
										autoComplete="off"
										defaultValue={licenseForm.key || ''}
										label={__('License Key', 'powered-cache')}
										name="license_key"
									/>
									<Button
										name="powered_cache_form_action"
										type="submit"
										value={actionValue}
										variant={
											licenseForm.licenseActive ? 'secondary' : 'primary'
										}
									>
										{licenseForm.licenseActive
											? __('Deactivate License', 'powered-cache')
											: __('Activate License', 'powered-cache')}
									</Button>
								</div>
							</div>
						</form>
					</div>
				</div>
			</div>
		</section>
	);
};

const DatabaseCleanupPanel = ({ hasSelectedTasks, isDirty, isSaving, onSave }) => {
	const formRef = useRef(null);
	const [isStarting, setIsStarting] = useState(false);
	const formUrl = appConfig.settingsFormUrl || window.location.href;
	const nonce = appConfig.settingsNonce || '';

	const runCleanup = () => {
		setIsStarting(true);

		const saveRequest = isDirty ? onSave() : Promise.resolve();

		saveRequest
			.then(() => {
				if (formRef.current) {
					formRef.current.submit();
				}
			})
			.catch(() => {
				setIsStarting(false);
			});
	};

	return (
		<div className="pc-settings-section-action">
			<div className="pc-settings-section-action__body">
				<strong>{__('Run Database Cleanup', 'powered-cache')}</strong>
				<p>
					{hasSelectedTasks
						? __(
								'Start the selected cleanup tasks once in the background. Scheduled cleanup is a separate Premium feature.',
								'powered-cache',
							)
						: __(
								'Select at least one cleanup task above before starting a database cleanup.',
								'powered-cache',
							)}
				</p>
			</div>
			<form action={formUrl} method="post" ref={formRef}>
				<input name="powered_cache_settings_nonce" type="hidden" value={nonce} />
				<input name="powered_cache_form_action" type="hidden" value="optimize_database" />
				<Button
					disabled={!hasSelectedTasks || isSaving || isStarting}
					isBusy={isStarting}
					onClick={runCleanup}
					type="button"
					variant="primary"
				>
					{isDirty
						? __('Save & Run Cleanup', 'powered-cache')
						: __('Run Cleanup Now', 'powered-cache')}
				</Button>
			</form>
		</div>
	);
};

const SettingsToolsActions = () => {
	const formUrl = appConfig.settingsFormUrl || window.location.href;
	const nonce = appConfig.settingsNonce || '';
	const confirmReset = (event) => {
		if (
			// eslint-disable-next-line no-alert
			!window.confirm(
				__(
					'Reset Powered Cache settings to their defaults? This cannot be undone.',
					'powered-cache',
				),
			)
		) {
			event.preventDefault();
		}
	};

	return (
		<div
			className="pc-settings-tools-actions"
			aria-label={__('Settings tools', 'powered-cache')}
		>
			<div className="pc-settings-tool-card">
				<div className="pc-settings-tool-card__body">
					<strong>{__('Export Settings', 'powered-cache')}</strong>
					<p>
						{__(
							'Download a portable JSON backup without sensitive credentials.',
							'powered-cache',
						)}
					</p>
				</div>
				<form action={formUrl} method="post">
					<input name="powered_cache_settings_nonce" type="hidden" value={nonce} />
					<Button
						name="powered_cache_form_action"
						type="submit"
						value="export_settings"
						variant="secondary"
					>
						{__('Export JSON', 'powered-cache')}
					</Button>
				</form>
			</div>

			<div className="pc-settings-tool-card">
				<div className="pc-settings-tool-card__body">
					<strong>{__('Import Settings', 'powered-cache')}</strong>
					<p>
						{__(
							'Restore a Powered Cache JSON export without removing data added by extensions.',
							'powered-cache',
						)}
					</p>
				</div>
				<form action={formUrl} encType="multipart/form-data" method="post">
					<input name="powered_cache_settings_nonce" type="hidden" value={nonce} />
					<input accept="application/json,.json" name="import_file" type="file" />
					<Button
						name="powered_cache_form_action"
						type="submit"
						value="import_settings"
						variant="secondary"
					>
						{__('Import JSON', 'powered-cache')}
					</Button>
				</form>
			</div>

			<div className="pc-settings-tool-card">
				<div className="pc-settings-tool-card__body">
					<strong>{__('Purge Cache', 'powered-cache')}</strong>
					<p>
						{__(
							'Clear generated cache files and object cache entries.',
							'powered-cache',
						)}
					</p>
				</div>
				<Button href={appConfig.purgeAllUrl || '#'} variant="secondary">
					{__('Purge All Cache', 'powered-cache')}
				</Button>
			</div>

			<div className="pc-settings-tool-card">
				<div className="pc-settings-tool-card__body">
					<strong>{__('Regenerate Configuration', 'powered-cache')}</strong>
					<p>
						{__(
							'Rewrite WP_CACHE, advanced-cache.php and object-cache.php from the saved settings, for example after another cache plugin was removed.',
							'powered-cache',
						)}
					</p>
				</div>
				<RegenerateConfigurationForm />
			</div>

			<div className="pc-settings-tool-card pc-settings-tool-card--danger">
				<div className="pc-settings-tool-card__body">
					<strong>{__('Reset Settings', 'powered-cache')}</strong>
					<p>
						{__(
							'Restore default settings while keeping the plugin installed.',
							'powered-cache',
						)}
					</p>
				</div>
				<form action={formUrl} method="post" onSubmit={confirmReset}>
					<input name="powered_cache_settings_nonce" type="hidden" value={nonce} />
					<Button
						isDestructive
						name="powered_cache_form_action"
						type="submit"
						value="reset_settings"
						variant="secondary"
					>
						{__('Reset Settings', 'powered-cache')}
					</Button>
				</form>
			</div>
		</div>
	);
};

const AdvisorSection = ({ onSelectSection = () => {}, profile = {}, systemStatus = {} }) => (
	<section id="pc-settings-section-advisor" className="pc-settings-advisor-section">
		<SystemStatusPanel onSelectSection={onSelectSection} systemStatus={systemStatus} />
		<SetupGuidePanel onSelectSection={onSelectSection} profile={profile} />
	</section>
);

const PremiumComparisonModal = ({ onClose }) => (
	<Modal
		className="pc-settings-premium-modal"
		onRequestClose={onClose}
		title={__('Unlock more performance with Premium', 'powered-cache')}
	>
		<p className="pc-settings-premium-modal__intro">
			{__(
				'Keep the familiar Powered Cache workflow while Premium automates the most time-consuming optimization work.',
				'powered-cache',
			)}
		</p>
		<div className="pc-settings-premium-comparison">
			<section className="pc-settings-premium-comparison__free">
				<h3>{__('Powered Cache Free', 'powered-cache')}</h3>
				<ul>
					<li>{__('Full-page caching and cache delivery controls', 'powered-cache')}</li>
					<li>{__('File, media, CDN, and database tools', 'powered-cache')}</li>
					<li>
						{__('Manual control over essential performance settings', 'powered-cache')}
					</li>
				</ul>
			</section>
			<section className="pc-settings-premium-comparison__premium">
				<h3>{__('Premium Features', 'powered-cache')}</h3>
				<ul>
					<li>
						{__(
							'Generate Critical CSS and remove unused CSS automatically',
							'powered-cache',
						)}
					</li>
					<li>{__('Detect and prioritize LCP resources', 'powered-cache')}</li>
					<li>
						{__(
							'Optimize and deliver images globally without using your server resources',
							'powered-cache',
						)}
					</li>
					<li>{__('Discover and preload URLs from XML sitemaps', 'powered-cache')}</li>
					<li>{__('Run database cleanups on a schedule', 'powered-cache')}</li>
					<li>{__('Unlock Premium integrations', 'powered-cache')}</li>
					<li>
						{__('Get priority support from the Powered Cache team', 'powered-cache')}
					</li>
				</ul>
			</section>
		</div>
		<div className="pc-settings-premium-modal__actions">
			<p>{__('Every Premium plan includes all features listed above.', 'powered-cache')}</p>
			<div className="pc-settings-premium-modal__buttons">
				<Button onClick={onClose} variant="tertiary">
					{__('Close', 'powered-cache')}
				</Button>
				<Button
					href={appConfig.upgradeUrl || 'https://poweredcache.com/pricing/'}
					rel="noopener noreferrer"
					target="_blank"
					variant="primary"
				>
					{__('Get Powered Cache Premium', 'powered-cache')}
				</Button>
			</div>
		</div>
	</Modal>
);

/**
 * Results that did not warm the cache, in the order they are explained.
 */
const PRELOAD_ISSUES = ['failed', 'not_found', 'redirect', 'not_cacheable', 'skipped'];

/**
 * Results that full preloads skip for a week before checking again.
 */
const PRELOAD_BACKOFF_ISSUES = ['not_found', 'redirect', 'not_cacheable'];

/**
 * Explain one preload result in plain language.
 *
 * @param {string} key Result key.
 * @param {number} count Number of pages with this result.
 * @returns {object} Title and help text.
 */
const preloadIssue = (key, count) => {
	const total = count.toLocaleString();
	switch (key) {
		case 'failed':
			return {
				title: sprintf(
					/* translators: %s: number of pages. */
					_n(
						'%s page could not be loaded',
						'%s pages could not be loaded',
						count,
						'powered-cache',
					),
					total,
				),
				help: __(
					'Your server returned an error or did not answer in time. These pages are tried again on the next preload.',
					'powered-cache',
				),
			};
		case 'not_found':
			return {
				title: sprintf(
					/* translators: %s: number of links. */
					_n(
						'%s link leads to a missing page',
						'%s links lead to missing pages',
						count,
						'powered-cache',
					),
					total,
				),
				help: __(
					'These addresses show a “page not found” error. Fix or remove them in your menus, sitemap or additional URLs.',
					'powered-cache',
				),
			};
		case 'redirect':
			return {
				title: sprintf(
					/* translators: %s: number of links. */
					_n(
						'%s link redirects to another address',
						'%s links redirect to other addresses',
						count,
						'powered-cache',
					),
					total,
				),
				help: __(
					'This is usually fine, for example for old or shortened links. Only the page they lead to can be cached.',
					'powered-cache',
				),
			};
		case 'not_cacheable':
			return {
				title: sprintf(
					/* translators: %s: number of pages. */
					_n(
						'%s page cannot be cached',
						'%s pages cannot be cached',
						count,
						'powered-cache',
					),
					total,
				),
				help: __(
					'These pages loaded but asked not to be cached. This is normal for carts, forms and pages that change for every visitor.',
					'powered-cache',
				),
			};
		default:
			return {
				title: sprintf(
					/* translators: %s: number of pages. */
					_n(
						'%s page is excluded in your settings',
						'%s pages are excluded in your settings',
						count,
						'powered-cache',
					),
					total,
				),
				help: __(
					'Pages that match your cache exclusions are never preloaded.',
					'powered-cache',
				),
			};
	}
};

/**
 * Whether the whole page cache was cleared after the last full preload ended.
 *
 * @param {object} full Full preload status from the REST API.
 * @returns {boolean} True when the last full preload no longer describes the cache.
 */
const cacheClearedSinceLastRun = (full) =>
	!!full.cache_cleared_label &&
	(Number(full.cache_cleared_at) || 0) > (Number(full.last_run?.finished_at) || 0);

/**
 * Describe what preloading is doing right now.
 *
 * @param {object} stats Preload status from the REST API.
 * @param {object} saved Saved settings.
 * @returns {object} Notice tone, title and detail.
 */
const preloadHeadline = (stats, saved) => {
	const full = stats.full || {};
	const run = full.current_run || {};
	const incremental = stats.incremental || {};
	const waiting = full.running ? run.waiting : incremental.waiting;
	const until = full.running ? run.next_check_label : incremental.next_check_label;
	const waits = {
		load: until
			? sprintf(
					/* translators: %s: time of day. */
					__(
						'Your server is busy, so preloading takes a break. It continues automatically around %s.',
						'powered-cache',
					),
					until,
				)
			: __(
					'Your server is busy, so preloading takes a break. It continues automatically.',
					'powered-cache',
				),
		request: until
			? sprintf(
					/* translators: %s: time of day. */
					__(
						'A page did not answer in time. It is tried again around %s.',
						'powered-cache',
					),
					until,
				)
			: __('A page did not answer in time. It is tried again shortly.', 'powered-cache'),
		scheduler: __(
			'Other background tasks run first. Preloading continues right after them.',
			'powered-cache',
		),
		worker: __(
			'Preloading continues the next time WordPress runs background tasks, usually within a minute.',
			'powered-cache',
		),
	};

	if (full.running) {
		return {
			tone: 'info',
			title:
				waiting === 'load'
					? __('Preloading is paused for a moment', 'powered-cache')
					: __('Preloading your pages', 'powered-cache'),
			detail:
				waits[waiting] ||
				(run.discovering
					? __(
							'Finding your pages and preloading them as they are found.',
							'powered-cache',
						)
					: __('All pages are found. Preloading the rest.', 'powered-cache')),
		};
	}
	if (full.starting) {
		return {
			tone: 'info',
			title: __('Starting a full preload', 'powered-cache'),
			detail: __(
				'It begins the next time WordPress runs background tasks, usually within a minute.',
				'powered-cache',
			),
		};
	}
	if (incremental.pending > 0) {
		return {
			tone: 'info',
			title: sprintf(
				/* translators: %s: number of pages. */
				_n(
					'Refreshing %s updated page',
					'Refreshing %s updated pages',
					incremental.pending,
					'powered-cache',
				),
				incremental.pending.toLocaleString(),
			),
			detail:
				waits[waiting] ||
				__(
					'Pages are preloaded again after they change or their cache expires.',
					'powered-cache',
				),
		};
	}
	if (!saved.enable_page_cache) {
		return {
			tone: 'warning',
			title: __('Page cache is off', 'powered-cache'),
			detail: __(
				'Preloading fills the page cache. Turn on page cache to use it.',
				'powered-cache',
			),
		};
	}
	const lastRun = full.last_run || {};
	if (cacheClearedSinceLastRun(full)) {
		return {
			tone: 'warning',
			title: __('The cache was cleared', 'powered-cache'),
			detail: sprintf(
				/* translators: %s: date and time. */
				__(
					'The whole page cache was cleared on %s and has not been preloaded since. Use Preload all pages now to warm it.',
					'powered-cache',
				),
				full.cache_cleared_label,
			),
		};
	}
	if (lastRun.finished_label && lastRun.stopped) {
		return {
			tone: 'warning',
			title: __('The last full preload was stopped', 'powered-cache'),
			detail: sprintf(
				/* translators: %s: date and time. */
				__(
					'It was stopped on %s before every page was checked. Use Preload all pages now to preload the rest.',
					'powered-cache',
				),
				lastRun.finished_label,
			),
		};
	}
	if (lastRun.finished_label) {
		return {
			tone: lastRun.failed > 0 ? 'warning' : 'success',
			title:
				lastRun.failed > 0
					? __('Preloading finished with some errors', 'powered-cache')
					: __('Your pages are preloaded', 'powered-cache'),
			detail: sprintf(
				/* translators: %s: date and time. */
				__('The last full preload finished on %s.', 'powered-cache'),
				lastRun.finished_label,
			),
		};
	}
	if (!saved.enable_cache_preload) {
		return {
			tone: 'info',
			title: __('Automatic preloading is off', 'powered-cache'),
			detail: __(
				'Turn on “Warm cache automatically” below so visitors get cached pages sooner.',
				'powered-cache',
			),
		};
	}
	return {
		tone: 'info',
		title: __('No full preload yet', 'powered-cache'),
		detail: __(
			'Use “Preload all pages now” to fill the cache for your whole site.',
			'powered-cache',
		),
	};
};

/**
 * Explain when pages are preloaded without the user doing anything.
 *
 * @param {object} saved Saved settings.
 * @param {object} full Full preload status.
 * @returns {string} Schedule summary.
 */
const preloadSchedule = (saved, full) => {
	const sentences = [];
	if (saved.enable_cache_preload) {
		sentences.push(__('Changed pages are preloaded again automatically.', 'powered-cache'));
	}
	if (saved.preload_full_mode === 'scheduled') {
		sentences.push(
			full?.next_run_label
				? sprintf(
						/* translators: %s: date and time. */
						__('Next full preload: %s.', 'powered-cache'),
						full.next_run_label,
					)
				: __('All pages are preloaded once a day.', 'powered-cache'),
		);
	} else if (saved.enable_cache_preload && saved.preload_full_mode !== 'manual') {
		sentences.push(
			__('All pages are preloaded again after the whole cache is cleared.', 'powered-cache'),
		);
	} else {
		sentences.push(__('Full preloads run only when you start one.', 'powered-cache'));
	}
	return sentences.join(' ');
};

/**
 * Show what preloading is doing, how it went and what needs attention.
 *
 * @param {object} props Component props.
 * @param {object} props.savedSettings Saved settings.
 * @returns {Element} Preload status panel.
 */
const PreloadStatus = ({ savedSettings }) => {
	const [stats, setStats] = useState(null);
	const [refresh, setRefresh] = useState(0);
	const [rebuilding, setRebuilding] = useState(false);
	const [stopping, setStopping] = useState(false);
	const [notice, setNotice] = useState('');
	const [error, setError] = useState('');
	const {
		enable_cache_preload: preloadEnabled,
		enable_page_cache: pageCacheEnabled,
		preload_full_mode: fullMode,
		preload_schedule_time: scheduleTime,
	} = savedSettings;

	useEffect(() => {
		let active = true;
		let timer;
		let loading = false;
		let busy = false;
		const load = (details) => {
			if (loading) {
				return;
			}
			loading = true;
			clearTimeout(timer);
			apiFetch({ path: route(`/settings/preload-stats?details=${details ? 1 : 0}`) })
				.then((result) => {
					loading = false;
					if (!active) {
						return;
					}
					// Polls skip the URL history, so keep the last one until the work settles.
					setStats((previous) =>
						details
							? result
							: {
									...result,
									incremental: {
										...previous?.incremental,
										...result.incremental,
									},
								},
					);
					setError('');
					const wasBusy = busy;
					busy = !!(
						result.full?.running ||
						result.full?.starting ||
						result.incremental?.pending > 0
					);
					if (busy) {
						// A queued full preload starts within about a minute, so check for it sooner.
						timer = setTimeout(
							() => {
								if (!document.hidden) {
									load(false);
								}
							},
							result.full?.starting ? 5000 : 20000,
						);
					} else if (wasBusy) {
						setNotice('');
						load(true);
					}
				})
				.catch(() => {
					loading = false;
					if (active) {
						setError(__('Could not load preload status.', 'powered-cache'));
					}
				});
		};
		const resume = () => {
			if (!document.hidden && busy) {
				load(false);
			}
		};
		load(true);
		document.addEventListener('visibilitychange', resume);
		return () => {
			active = false;
			clearTimeout(timer);
			document.removeEventListener('visibilitychange', resume);
		};
	}, [refresh, preloadEnabled, pageCacheEnabled, fullMode, scheduleTime]);

	const rebuild = () => {
		setRebuilding(true);
		setNotice('');
		apiFetch({ path: route('/settings/preload-rebuild'), method: 'POST' })
			.then(() => {
				setNotice(
					__('Full preload started. This status updates while it runs.', 'powered-cache'),
				);
				setRefresh((value) => value + 1);
			})
			.catch((failure) => {
				setNotice(
					failure.message || __('Could not start the full preload.', 'powered-cache'),
				);
			})
			.finally(() => setRebuilding(false));
	};

	const stop = () => {
		setStopping(true);
		setNotice('');
		apiFetch({ path: route('/settings/preload-cancel'), method: 'POST' })
			.then(() => {
				setNotice(
					__(
						'Preload stopped. Pages that were already preloaded stay cached.',
						'powered-cache',
					),
				);
				setRefresh((value) => value + 1);
			})
			.catch((failure) => {
				setNotice(failure.message || __('Could not stop the preload.', 'powered-cache'));
			})
			.finally(() => setStopping(false));
	};

	const full = stats?.full;
	const run = full?.current_run;
	const lastRun = full?.last_run;
	const history = stats?.incremental;
	let headline = {
		tone: error ? 'warning' : 'info',
		title: error || __('Checking preload status…', 'powered-cache'),
	};
	if (stats) {
		headline = preloadHeadline(stats, savedSettings);
	}

	let results = null;
	let resultsLabel = '';
	if (full?.running) {
		results = run?.results;
		resultsLabel = __('This preload so far', 'powered-cache');
	} else if (full && cacheClearedSinceLastRun(full)) {
		// The last run's pages were removed from the cache, so its counts no longer describe it.
		results = null;
	} else if (lastRun?.finished_label) {
		results = lastRun;
		resultsLabel = lastRun.stopped
			? __('Before the preload was stopped', 'powered-cache')
			: __('Last full preload', 'powered-cache');
	} else if (typeof history?.history_days === 'number') {
		results = history;
		resultsLabel = sprintf(
			/* translators: %s: number of days. */
			_n('Last %s day', 'Last %s days', history.history_days, 'powered-cache'),
			history.history_days.toLocaleString(),
		);
	}
	const count = (key) => Number(results?.[key]) || 0;
	const ready = count('warmed') + count('cached');
	const skipped = PRELOAD_ISSUES.filter((key) => key !== 'failed').reduce(
		(sum, key) => sum + count(key),
		0,
	);
	const issues = PRELOAD_ISSUES.filter((key) => count(key) > 0);
	const hasResults = ready + skipped + count('failed') > 0;

	const checked = Number(run?.processed) || 0;
	const found = checked + (Number(run?.pending) || 0);
	const estimate = Number(run?.estimate) || 0;
	// Until every page is found, measure progress against the estimate, or what was found if that is more.
	let total = 0;
	if (run && !run.discovering) {
		total = found;
	} else if (run && estimate) {
		total = Math.max(estimate, found);
	}
	let progressLabel;
	if (run?.discovering && total > 0) {
		progressLabel = sprintf(
			/* translators: 1: pages checked, 2: estimated pages in this preload. */
			__('%1$s of about %2$s pages checked', 'powered-cache'),
			checked.toLocaleString(),
			total.toLocaleString(),
		);
	} else if (total > 0) {
		progressLabel = sprintf(
			/* translators: 1: pages checked, 2: pages in this preload. */
			__('%1$s of %2$s pages checked', 'powered-cache'),
			checked.toLocaleString(),
			total.toLocaleString(),
		);
	} else {
		progressLabel = sprintf(
			/* translators: %s: number of pages. */
			_n('%s page checked so far', '%s pages checked so far', checked, 'powered-cache'),
			checked.toLocaleString(),
		);
	}

	return (
		<div className="pc-settings-feedback pc-preload-status">
			<div
				className={`components-notice is-${headline.tone}`}
				role="region"
				aria-label={__('Preload status', 'powered-cache')}
			>
				<div className="components-notice__content">
					<div aria-live="polite">
						<p className="pc-preload-status__title">
							<strong>{headline.title}</strong>
						</p>
						{headline.detail && <p>{headline.detail}</p>}
						{full?.running && checked > 0 && (
							<div className="pc-preload-status__progress">
								{total > 0 && (
									<progress max={total} value={checked}>
										{Math.round((checked / total) * 100)}%
									</progress>
								)}
								<span>{progressLabel}</span>
							</div>
						)}
					</div>
					{stats && hasResults && (
						<>
							<p className="pc-preload-status__label">{resultsLabel}</p>
							<div className="pc-settings-overview pc-preload-status__results">
								<MetricCard
									label={__('Ready for visitors', 'powered-cache')}
									tone="good"
									value={ready.toLocaleString()}
									description={__(
										'Preloaded or already cached.',
										'powered-cache',
									)}
								/>
								<MetricCard
									label={__('Not preloaded', 'powered-cache')}
									value={skipped.toLocaleString()}
									description={
										skipped > 0
											? __('See the reasons below.', 'powered-cache')
											: __('Every page could be preloaded.', 'powered-cache')
									}
								/>
								<MetricCard
									label={__('Errors', 'powered-cache')}
									tone={count('failed') > 0 ? 'warning' : 'neutral'}
									value={count('failed').toLocaleString()}
									description={
										count('failed') > 0
											? __(
													'Tried again on the next preload.',
													'powered-cache',
												)
											: __('Every page answered.', 'powered-cache')
									}
								/>
							</div>
						</>
					)}
					{stats && hasResults && issues.length > 0 && (
						<details className="pc-preload-status__issues">
							<summary>
								{__('Why were some pages not preloaded?', 'powered-cache')}
							</summary>
							<ul>
								{issues.map((key) => {
									const issue = preloadIssue(key, count(key));
									const examples = history?.examples?.[key] || [];
									return (
										<li key={key}>
											<strong>{issue.title}</strong>
											<p>{issue.help}</p>
											{examples.length > 0 && (
												<>
													<p>{__('Recent examples:', 'powered-cache')}</p>
													<ul>
														{examples.map((url) => (
															<li key={url}>
																<a
																	href={url}
																	target="_blank"
																	rel="noopener noreferrer"
																>
																	{url}
																</a>
															</li>
														))}
													</ul>
												</>
											)}
										</li>
									);
								})}
							</ul>
							{issues.some((key) => PRELOAD_BACKOFF_ISSUES.includes(key)) && (
								<p>
									{__(
										'Missing, redirecting and uncacheable pages are checked again after a week, or right away when you preload all pages.',
										'powered-cache',
									)}
								</p>
							)}
						</details>
					)}
					{stats && !full?.running && <p>{preloadSchedule(savedSettings, full)}</p>}
					{(notice || (stats && error)) && <p role="status">{notice || error}</p>}
					<p className="pc-preload-status__actions">
						{stats?.can_rebuild && !full?.running && !full?.starting && (
							<Button variant="secondary" disabled={rebuilding} onClick={rebuild}>
								{rebuilding
									? __('Starting…', 'powered-cache')
									: __('Preload all pages now', 'powered-cache')}
							</Button>
						)}
						{((full?.running && !run?.cli) || full?.starting) && (
							<Button
								variant="secondary"
								isDestructive
								disabled={stopping}
								onClick={stop}
							>
								{stopping
									? __('Stopping…', 'powered-cache')
									: __('Stop preload', 'powered-cache')}
							</Button>
						)}
						<Button
							variant="tertiary"
							onClick={() => {
								setNotice('');
								setRefresh((value) => value + 1);
							}}
						>
							{__('Refresh', 'powered-cache')}
						</Button>
					</p>
					{full?.running && run?.cli && (
						<p className="pc-preload-status__hint">
							{__(
								'This preload runs in WP-CLI. Stop it in the terminal.',
								'powered-cache',
							)}
						</p>
					)}
					{stats?.can_rebuild && !full?.running && !full?.starting && (
						<p className="pc-preload-status__hint">
							{__(
								'Checks every page again, including pages skipped earlier, and preloads those that are not cached. Your current cache is kept.',
								'powered-cache',
							)}
						</p>
					)}
				</div>
			</div>
		</div>
	);
};

const SettingsApp = () => {
	const [manifest, setManifest] = useState(null);
	const [settings, setSettings] = useState({});
	const [initialSettings, setInitialSettings] = useState({});
	const [sensitiveSettings, setSensitiveSettings] = useState({});
	const [validation, setValidation] = useState(null);
	const [systemStatus, setSystemStatus] = useState(null);
	const [setupProfile, setSetupProfile] = useState(null);
	const [activeSection, setActiveSection] = useState('');
	const [isLoading, setIsLoading] = useState(true);
	const [isSaving, setIsSaving] = useState(false);
	const [isApplyingRecommended, setIsApplyingRecommended] = useState(false);
	const [notice, setNotice] = useState(null);
	const [objectCacheNotice, setObjectCacheNotice] = useState(null);
	const [premiumInfo, setPremiumInfo] = useState(appConfig.premium || {});
	const [generatingCssService, setGeneratingCssService] = useState('');
	const [updatingCompatibilitySource, setUpdatingCompatibilitySource] = useState('');
	const [isPremiumComparisonOpen, setIsPremiumComparisonOpen] = useState(false);

	useEffect(() => {
		Promise.all([
			apiFetch({ path: route('/settings/manifest') }),
			apiFetch({ path: route('/settings') }),
		])
			.then(([manifestResponse, stateResponse]) => {
				setManifest(manifestResponse);
				setSettings(stateResponse.settings || {});
				setInitialSettings(stateResponse.settings || {});
				setSensitiveSettings(stateResponse.sensitive_settings || {});
				setValidation(stateResponse.validation || null);
				setSystemStatus(stateResponse.system_status || null);
				setSetupProfile(stateResponse.setup_profile || null);
				setActiveSection(resolveActiveSection(manifestResponse));

				if (
					requestedSection() &&
					!orderedSectionKeys(manifestResponse).includes(requestedSection())
				) {
					syncSectionUrl(resolveActiveSection(manifestResponse), true);
				}
			})
			.catch(() => {
				setNotice({
					status: 'error',
					message: __('Settings could not be loaded.', 'powered-cache'),
				});
			})
			.finally(() => {
				setIsLoading(false);
			});
	}, []);

	useEffect(() => {
		if (!manifest) {
			return undefined;
		}

		const handlePopState = () => {
			setActiveSection(resolveActiveSection(manifest));
		};

		window.addEventListener('popstate', handlePopState);

		return () => {
			window.removeEventListener('popstate', handlePopState);
		};
	}, [manifest]);

	useEffect(() => {
		if (!manifest) {
			return undefined;
		}

		const adminMenuLinks = Array.from(
			document.querySelectorAll('#adminmenu a[href*="page=powered-cache"]'),
		);
		const handleAdminMenuClick = (event) => {
			const link = event.currentTarget;
			const sectionKey = resolveSectionFromUrl(manifest, link.href);

			if (
				!sectionKey ||
				event.defaultPrevented ||
				event.button !== 0 ||
				event.metaKey ||
				event.ctrlKey ||
				event.shiftKey ||
				event.altKey
			) {
				return;
			}

			event.preventDefault();
			setActiveSection(sectionKey);
			syncSectionUrl(sectionKey);
		};

		adminMenuLinks.forEach((link) => {
			link.addEventListener('click', handleAdminMenuClick);
		});

		return () => {
			adminMenuLinks.forEach((link) => {
				link.removeEventListener('click', handleAdminMenuClick);
			});
		};
	}, [manifest]);

	useEffect(() => {
		syncAdminMenuSection(activeSection, manifest);
	}, [activeSection, manifest]);

	useEffect(() => {
		if (!objectCacheNeedsAlloptionsCheck(settings.object_cache)) {
			setObjectCacheNotice(null);

			return undefined;
		}

		const abortController = new AbortController();
		const formData = new window.FormData();

		formData.append('action', 'powered_cache_check_alloptions');
		formData.append('nonce', appConfig.settingsNonce || '');

		window
			.fetch(appConfig.ajaxUrl || window.ajaxurl || 'admin-ajax.php', {
				body: formData,
				credentials: 'same-origin',
				method: 'POST',
				signal: abortController.signal,
			})
			.then((response) => response.json())
			.then((response) => {
				if (abortController.signal.aborted) {
					return;
				}

				if (!response.success || !response.data || response.data.status === 'good') {
					setObjectCacheNotice(null);

					return;
				}

				setObjectCacheNotice({
					code: `alloptions_${response.data.status}`,
					key: 'object_cache',
					message:
						textFromHtml(response.data.message) ||
						__(
							'Autoloaded options could affect persistent object cache performance.',
							'powered-cache',
						),
					severity: response.data.status === 'critical' ? 'error' : 'warning',
				});
			})
			.catch((error) => {
				if (error.name === 'AbortError') {
					return;
				}

				setObjectCacheNotice({
					code: 'alloptions_check_failed',
					key: 'object_cache',
					message: __(
						'Autoloaded options could not be checked before enabling this object cache backend.',
						'powered-cache',
					),
					severity: 'warning',
				});
			});

		return () => {
			abortController.abort();
		};
	}, [settings.object_cache]);

	useEffect(() => {
		const cssOptimization = premiumInfo.cssOptimization || {};
		const services = Object.values(cssOptimization.services || {});
		const hasProcessingService = services.some((service) => service.state === 'processing');

		if (!cssOptimization.statusPath || !hasProcessingService) {
			return undefined;
		}

		const abortController = new AbortController();
		const intervalId = window.setInterval(() => {
			apiFetch({
				path: route(cssOptimization.statusPath),
				signal: abortController.signal,
			})
				.then((response) => {
					if (response && response.cssOptimization) {
						setPremiumInfo((currentPremiumInfo) => ({
							...currentPremiumInfo,
							cssOptimization: response.cssOptimization,
						}));
					}
				})
				.catch(() => {});
		}, 10000);

		return () => {
			abortController.abort();
			window.clearInterval(intervalId);
		};
	}, [premiumInfo.cssOptimization]);

	const sections = useMemo(() => {
		if (!manifest) {
			return [];
		}

		return Object.entries(manifest.sections || {}).sort(
			([, first], [, second]) => first.order - second.order,
		);
	}, [manifest]);

	const fieldsBySection = useMemo(() => {
		if (!manifest) {
			return {};
		}

		return Object.values(manifest.fields || {}).reduce((groups, field) => {
			if (!groups[field.section]) {
				groups[field.section] = [];
			}

			groups[field.section].push(field);
			groups[field.section].sort((first, second) => first.order - second.order);

			return groups;
		}, {});
	}, [manifest]);

	const isDirty = JSON.stringify(settings) !== JSON.stringify(initialSettings);

	const updateSetting = (key, value) => {
		setSettings((currentSettings) => ({
			...currentSettings,
			[key]: value,
		}));
		setValidation(null);
	};

	const updateActiveSection = (sectionKey) => {
		setActiveSection(sectionKey);
		syncSectionUrl(sectionKey);
	};

	const refreshCssOptimizationStatus = () => {
		const cssOptimization = premiumInfo.cssOptimization || {};

		if (!cssOptimization.statusPath) {
			return Promise.resolve();
		}

		return apiFetch({
			path: route(cssOptimization.statusPath),
		})
			.then((response) => {
				if (response && response.cssOptimization) {
					setPremiumInfo((currentPremiumInfo) => ({
						...currentPremiumInfo,
						cssOptimization: response.cssOptimization,
					}));
				}
			})
			.catch(() => {});
	};

	const persistSettings = () => {
		setIsSaving(true);
		setNotice(null);

		return apiFetch({
			path: route('/settings'),
			method: 'POST',
			data: {
				settings,
			},
		})
			.then((response) => {
				const nextSettings = response.settings || settings;

				setSettings(nextSettings);
				setInitialSettings(nextSettings);
				setSensitiveSettings(response.sensitive_settings || {});
				setValidation(response.validation || null);
				setSystemStatus(response.system_status || null);
				setSetupProfile(response.setup_profile || null);
				setNotice({
					status: 'success',
					message: __('Settings saved.', 'powered-cache'),
				});

				refreshCssOptimizationStatus();
			})
			.catch((error) => {
				setNotice({
					status: 'error',
					message: __('Settings could not be saved.', 'powered-cache'),
				});

				throw error;
			})
			.finally(() => {
				setIsSaving(false);
			});
	};

	const saveSettings = () => {
		persistSettings().catch(() => {});
	};

	const applyRecommendedSetup = () => {
		if (
			isDirty &&
			// eslint-disable-next-line no-alert
			!window.confirm(
				__(
					'Apply site defaults? Unsaved changes will be replaced by the site-aware defaults.',
					'powered-cache',
				),
			)
		) {
			return;
		}

		setIsApplyingRecommended(true);
		setNotice(null);

		apiFetch({
			path: route('/settings/recommended'),
			method: 'POST',
		})
			.then((response) => {
				const nextSettings = response.settings || settings;

				setSettings(nextSettings);
				setInitialSettings(nextSettings);
				setSensitiveSettings(response.sensitive_settings || {});
				setValidation(response.validation || null);
				setSystemStatus(response.system_status || null);
				setSetupProfile(response.setup_profile || null);
				setNotice({
					status: 'success',
					message: __(
						'The site defaults were applied. You can customize any setting.',
						'powered-cache',
					),
				});

				refreshCssOptimizationStatus();
			})
			.catch(() => {
				setNotice({
					status: 'error',
					message: __('The site defaults could not be applied.', 'powered-cache'),
				});
			})
			.finally(() => {
				setIsApplyingRecommended(false);
			});
	};

	const generateCssOptimization = useCallback(
		(serviceKey, service = {}) => {
			const cssOptimization = premiumInfo.cssOptimization || {};

			if (!cssOptimization.generatePath) {
				return;
			}

			setGeneratingCssService(serviceKey);
			setNotice(null);

			apiFetch({
				path: route(cssOptimization.generatePath),
				method: 'POST',
				data: {
					service: serviceKey,
				},
			})
				.then((response) => {
					if (response && response.cssOptimization) {
						setPremiumInfo((currentPremiumInfo) => ({
							...currentPremiumInfo,
							cssOptimization: response.cssOptimization,
						}));
					}

					setNotice({
						status: 'success',
						message:
							(response && response.message) ||
							sprintf(
								/* translators: %s: CSS optimization service label. */
								__('%s generation has started.', 'powered-cache'),
								service.label || labelFromKey(serviceKey),
							),
					});
				})
				.catch((error) => {
					if (error && error.data && error.data.cssOptimization) {
						setPremiumInfo((currentPremiumInfo) => ({
							...currentPremiumInfo,
							cssOptimization: error.data.cssOptimization,
						}));
					}

					setNotice({
						status: 'error',
						message:
							(error && error.message) ||
							sprintf(
								/* translators: %s: CSS optimization service label. */
								__('%s generation could not be started.', 'powered-cache'),
								service.label || labelFromKey(serviceKey),
							),
					});
				})
				.finally(() => {
					setGeneratingCssService('');
				});
		},
		[premiumInfo.cssOptimization],
	);

	useEffect(() => {
		const requestedService = requestedCssGeneration();

		if (!requestedService || activeSection !== 'file_optimization' || generatingCssService) {
			return;
		}

		const cssOptimization = premiumInfo.cssOptimization || {};
		const service = (cssOptimization.services || {})[requestedService];

		if (!cssOptimization.generatePath || !service) {
			return;
		}

		clearCssGenerationRequest();
		generateCssOptimization(requestedService, service);
	}, [activeSection, generateCssOptimization, generatingCssService, premiumInfo.cssOptimization]);

	const toggleCompatibilitySource = (source, disabled) => {
		const cssOptimization = premiumInfo.cssOptimization || {};

		if (!source || !source.key || !cssOptimization.compatibilitySourcePath) {
			return;
		}

		setUpdatingCompatibilitySource(source.key);
		setNotice(null);

		apiFetch({
			path: route(cssOptimization.compatibilitySourcePath),
			method: 'POST',
			data: {
				source: source.key,
				disabled,
			},
		})
			.then((response) => {
				if (response && response.cssOptimization) {
					setPremiumInfo((currentPremiumInfo) => ({
						...currentPremiumInfo,
						cssOptimization: response.cssOptimization,
					}));
				}

				setNotice({
					status: 'success',
					message: disabled
						? __('Compatibility safeguard paused.', 'powered-cache')
						: __('Compatibility safeguard resumed.', 'powered-cache'),
				});
			})
			.catch(() => {
				setNotice({
					status: 'error',
					message: __('Compatibility safeguard could not be updated.', 'powered-cache'),
				});
			})
			.finally(() => {
				setUpdatingCompatibilitySource('');
			});
	};

	if (isLoading) {
		return (
			<div className="pc-settings-loading-state">
				<Spinner />
				<span>{__('Loading settings...', 'powered-cache')}</span>
			</div>
		);
	}

	if (!manifest) {
		return (
			<Notice status="error" isDismissible={false}>
				{__('Settings manifest is not available.', 'powered-cache')}
			</Notice>
		);
	}

	const activeFields = fieldsBySection[activeSection] || [];
	const activeSectionData = manifest.sections[activeSection] || {};
	const premiumFields = Object.values(manifest.fields || {}).filter((field) => field.premium);
	const imageDelivery = premiumInfo.imageDelivery || null;
	const cssOptimization = premiumInfo.cssOptimization || null;
	const validationIssuesByKey = issuesByKey(validation);
	const fieldIssuesByKey = {
		...validationIssuesByKey,
		...(objectCacheNotice
			? {
					object_cache: [
						...(validationIssuesByKey.object_cache || []),
						objectCacheNotice,
					],
				}
			: {}),
	};
	const isLicenseSection = activeSection === 'license' && !!premiumInfo.licenseForm;
	const enabledCoreCount = [
		settings.enable_page_cache,
		settings.cache_mobile,
		settings.gzip_compression,
		settings.enable_lazy_load,
		settings.enable_cache_preload,
	].filter(Boolean).length;
	const isAdvisorSection = activeSection === 'advisor';
	const hasSelectedDatabaseCleanupTasks = databaseCleanupSettingKeys.some(
		(key) => !!settings[key],
	);
	let mainSection = (
		<>
			{activeSection === 'preload' && <PreloadStatus savedSettings={initialSettings} />}
			<SettingsSection
				fields={activeFields}
				issuesBySetting={fieldIssuesByKey}
				onChange={updateSetting}
				section={activeSectionData}
				sectionKey={activeSection}
				sensitiveSettings={sensitiveSettings}
				settings={settings}
				footer={
					activeSection === 'database' ? (
						<DatabaseCleanupPanel
							hasSelectedTasks={hasSelectedDatabaseCleanupTasks}
							isDirty={isDirty}
							isSaving={isSaving}
							onSave={persistSettings}
						/>
					) : null
				}
			/>
			{activeSection === 'misc' && <SettingsToolsActions />}
		</>
	);

	if (isLicenseSection) {
		mainSection = <LicenseSection section={activeSectionData} premiumInfo={premiumInfo} />;
	} else if (isAdvisorSection) {
		mainSection = (
			<AdvisorSection
				onSelectSection={updateActiveSection}
				profile={setupProfile}
				systemStatus={systemStatus}
			/>
		);
	}

	return (
		<div className="pc-settings-shell">
			<header className="pc-settings-header">
				<div className="pc-settings-header__content">
					<div>
						<p className="pc-settings-eyebrow">
							{__('Performance Control Center', 'powered-cache')}
						</p>
						<h1>{__('Powered Cache', 'powered-cache')}</h1>
						<p>
							{__(
								'Configure cache, optimization, media delivery, and integrations from one focused screen.',
								'powered-cache',
							)}
						</p>
					</div>
					<div
						className="pc-settings-header__meta"
						aria-label={__('Plan status', 'powered-cache')}
					>
						<span className="pc-settings-status-pill pc-settings-status-pill--plan">
							{appConfig.isPremium
								? __('Premium plan', 'powered-cache')
								: __('Free plan', 'powered-cache')}
						</span>
						<span className="pc-settings-header__license">
							{appConfig.isPremium
								? premiumInfo.licenseMessage ||
									__(
										'Advanced optimization controls are unlocked.',
										'powered-cache',
									)
								: __(
										'Premium features are shown next to related settings.',
										'powered-cache',
									)}
						</span>
					</div>
				</div>
				<div className="pc-settings-header__actions">
					<Button href={appConfig.docsUrl || '#'} target="_blank" variant="secondary">
						{__('Documentation', 'powered-cache')}
					</Button>
					{!appConfig.isPremium && (
						<Button
							href={appConfig.upgradeUrl || '#'}
							rel="noopener noreferrer"
							target="_blank"
							variant="primary"
						>
							{__('Upgrade', 'powered-cache')}
						</Button>
					)}
				</div>
			</header>

			{notice && (
				<div className="pc-settings-feedback">
					<Notice onRemove={() => setNotice(null)} status={notice.status}>
						{notice.message}
					</Notice>
				</div>
			)}

			<ValidationSummary
				fields={manifest.fields || {}}
				onSelectSection={updateActiveSection}
				validation={validation}
			/>

			{activeSection === 'cache' && (
				<>
					<div
						className="pc-settings-overview"
						aria-label={__('Settings overview', 'powered-cache')}
					>
						<MetricCard
							description={__(
								'HTML cache delivery for anonymous visits.',
								'powered-cache',
							)}
							label={__('Page Cache', 'powered-cache')}
							tone={settings.enable_page_cache ? 'good' : 'warning'}
							value={
								settings.enable_page_cache
									? __('Enabled', 'powered-cache')
									: __('Disabled', 'powered-cache')
							}
						/>
						<MetricCard
							description={__(
								'Persistent backend for dynamic WordPress data.',
								'powered-cache',
							)}
							label={__('Object Cache', 'powered-cache')}
							tone={
								settings.object_cache && settings.object_cache !== 'off'
									? 'good'
									: 'neutral'
							}
							value={
								settings.object_cache && settings.object_cache !== 'off'
									? settings.object_cache
									: __('Off', 'powered-cache')
							}
						/>
						<MetricCard
							description={__(
								'Core optimizations currently switched on.',
								'powered-cache',
							)}
							label={__('Active Controls', 'powered-cache')}
							tone="good"
							value={`${enabledCoreCount}/5`}
						/>
						<MetricCard
							description={
								appConfig.isPremium
									? premiumInfo.licenseMessage ||
										__(
											'Premium optimizations are available on this site.',
											'powered-cache',
										)
									: __(
											'Premium features are shown next to related settings.',
											'powered-cache',
										)
							}
							label={
								appConfig.isPremium
									? __('License', 'powered-cache')
									: __('Premium Features', 'powered-cache')
							}
							tone={
								appConfig.isPremium && !premiumInfo.licenseActive
									? 'warning'
									: 'premium'
							}
							value={
								appConfig.isPremium
									? labelFromKey(premiumInfo.licenseStatus || 'unknown')
									: premiumFields.length
							}
						/>
					</div>
					{!(setupProfile && setupProfile.site_defaults_applied) && (
						<RecommendedSetupPanel
							disabled={isApplyingRecommended || isSaving}
							onApply={applyRecommendedSetup}
							profile={setupProfile}
						/>
					)}
				</>
			)}

			{!appConfig.isPremium && (
				<div className="pc-settings-upgrade-panel">
					<div>
						<span className="pc-settings-badge">{__('Premium', 'powered-cache')}</span>
						<h2>{__('Unlock the high-impact optimization layer', 'powered-cache')}</h2>
						<p>
							{__(
								'Add Critical CSS, unused CSS cleanup, LCP optimization, and image delivery without changing how you manage the plugin.',
								'powered-cache',
							)}
						</p>
					</div>
					<Button
						aria-haspopup="dialog"
						onClick={() => setIsPremiumComparisonOpen(true)}
						variant="primary"
					>
						{__('Compare Premium', 'powered-cache')}
					</Button>
				</div>
			)}

			{isPremiumComparisonOpen && (
				<PremiumComparisonModal onClose={() => setIsPremiumComparisonOpen(false)} />
			)}

			<div className="pc-settings-layout pc-settings-layout--nav-hidden">
				<nav
					className="pc-settings-nav"
					aria-label={__('Settings sections', 'powered-cache')}
					hidden
				>
					{sections.map(([sectionKey, section]) => (
						<button
							aria-current={sectionKey === activeSection ? 'page' : undefined}
							className={sectionKey === activeSection ? 'is-active' : ''}
							key={sectionKey}
							onClick={() => updateActiveSection(sectionKey)}
							type="button"
						>
							{section.label}
						</button>
					))}
				</nav>

				<div className="pc-settings-content">
					{appConfig.isPremium && imageDelivery && activeSection === 'media' && (
						<ImageDeliveryPanel imageDelivery={imageDelivery} />
					)}
					{appConfig.isPremium &&
						cssOptimization &&
						activeSection === 'file_optimization' && (
							<CssOptimizationPanel
								cssOptimization={cssOptimization}
								docsUrl={appConfig.docsUrl || '#'}
								generatingService={generatingCssService}
								onGenerate={generateCssOptimization}
								onToggleCompatibilitySource={toggleCompatibilitySource}
								settings={settings}
								updatingCompatibilitySource={updatingCompatibilitySource}
							/>
						)}
					{mainSection}
				</div>
			</div>

			{!isLicenseSection && !isAdvisorSection && (
				<footer className="pc-settings-savebar">
					<span>
						{isDirty
							? __('You have unsaved changes.', 'powered-cache')
							: __('All changes saved.', 'powered-cache')}
					</span>
					<Button
						disabled={!isDirty || isSaving}
						isBusy={isSaving}
						onClick={saveSettings}
						variant="primary"
					>
						{__('Save Settings', 'powered-cache')}
					</Button>
				</footer>
			)}
		</div>
	);
};

const mountNode = document.getElementById('powered-cache-settings-app');

if (mountNode) {
	if (createRoot) {
		createRoot(mountNode).render(<SettingsApp />);
	} else {
		render(<SettingsApp />, mountNode);
	}
}
