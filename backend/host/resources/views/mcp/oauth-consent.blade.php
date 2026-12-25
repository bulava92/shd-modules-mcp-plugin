<!doctype html>
<html lang="{{ e(app()->getLocale()) }}">
	<head>
		<meta charset="utf-8">
		<meta name="viewport" content="width=device-width,initial-scale=1">
		<meta name="csp-nonce" content="{{ csp_nonce() }}">
		<title>{{ e(tr('Mcp_OAuth_ConsentTitle')) }}</title>
		@if(!app()->isProduction())
		<script src="{{ asset_ver('js/core/theme_bootstrap.js') }}"></script>
		@else
		<script src="{{ asset_ver('js/build/theme_bootstrap.bundle.obf.js') }}"></script>
		@endif
		<link rel="stylesheet" href="{{ asset_ver('css/components/tokens.css') }}">
		<link rel="stylesheet" href="{{ asset_ver('css/base.css') }}">
		<link rel="stylesheet" href="{{ asset_ver('css/components/buttons.css') }}">
		<link rel="stylesheet" href="{{ asset_ver('css/pages/profile.css') }}">
		<link rel="stylesheet" href="{{ asset_ver('css/pages/auth_shared.css') }}">
		<link rel="stylesheet" href="{{ asset_ver('css/pages/login.css') }}">
		<link rel="stylesheet" href="{{ asset_ver('css/pages/mcp_oauth_consent.css') }}">
		@if(!app()->isProduction())
		<script src="{{ asset_ver('js/shd_svg_icon_markup.js') }}" defer></script>
		<script src="{{ asset_ver('js/shd_svg_icons.js') }}" defer></script>
		@else
		<script src="{{ asset_ver('js/build/shd_svg_icons.bundle.obf.js') }}" defer></script>
		@endif
	</head>
	<body class="login-page mcp-oauth-page">
		<div class="page-center">
			<main class="page-wrap auth-page-wrap">
				<form class="card auth-card auth-form profile-card-theme" method="post" action="{{ route('mcp.oauth.authorize') }}">
					@csrf
					<input type="hidden" name="organization_id" value="{{ $organizationId }}">
					@if (! empty($consentRef))
						<input type="hidden" name="consent_ref" value="{{ $consentRef }}">
					@endif
					@foreach (['response_type', 'client_id', 'redirect_uri', 'scope', 'state', 'resource', 'code_challenge', 'code_challenge_method'] as $field)
						@if (array_key_exists($field, $requestData))
							<input type="hidden" name="{{ $field }}" value="{{ $requestData[$field] }}">
						@endif
					@endforeach

					<div class="auth-card__head">
						<span class="auth-card__icon" aria-hidden="true"><span data-svg-icon="lock" data-svg-size="sm"></span></span>
						<div class="auth-card__title-wrap">
							<h1 class="auth-title">{{ e(tr('Mcp_OAuth_ConsentTitle')) }}</h1>
							<p class="auth-card__subtitle">{{ e(tr('Mcp_OAuth_ConsentPrompt')) }}</p>
						</div>
					</div>
					<div class="auth-card__body">
						<section class="mcp-oauth-client" aria-label="{{ e(tr('Mcp_OAuth_Client')) }}">
							<p class="mcp-oauth-label">{{ e(tr('Mcp_OAuth_Client')) }}</p>
							<p class="mcp-oauth-client-name">{{ e($clientName) }}</p>
							@if($clientName !== $clientId)
								<p class="mcp-oauth-client-id"><span>{{ e(tr('Mcp_OAuth_ClientId')) }}:</span> <code>{{ e($clientId) }}</code></p>
							@endif
						</section>

						<dl class="mcp-oauth-details">
							<div>
								<dt>{{ e(tr('Mcp_OAuth_Redirect')) }}</dt>
								<dd><code>{{ e($requestData['redirect_uri']) }}</code></dd>
							</div>
							<div>
								<dt>{{ e(tr('Mcp_OAuth_Resource')) }}</dt>
								<dd><code>{{ e($requestData['resource']) }}</code></dd>
							</div>
						</dl>

						<section class="mcp-oauth-permissions" aria-labelledby="mcp-oauth-permissions-title">
							<h2 id="mcp-oauth-permissions-title" class="mcp-oauth-label">{{ e(tr('Mcp_OAuth_Scopes')) }}</h2>
							<ul>
								@foreach (explode(' ', $scope) as $scopeName)
									<li>
										<strong>{{ e(tr('Mcp_OAuth_Scope_'.$scopeName.'_Label')) }}</strong>
										<p>{{ e(tr('Mcp_OAuth_Scope_'.$scopeName.'_Description')) }}</p>
									</li>
								@endforeach
							</ul>
						</section>

						<dl class="mcp-oauth-identity">
							<div>
								<dt>{{ e(tr('Mcp_OAuth_Account')) }}</dt>
								<dd>{{ e($account) }}@if($accountEmail !== '' && $accountEmail !== $account) <span>{{ e($accountEmail) }}</span>@endif</dd>
							</div>
							<div>
								<dt>{{ e(tr('Mcp_OAuth_Organization')) }}</dt>
								<dd>@if(trim($organizationName) !== ''){{ e($organizationName) }}@else{{ e(tr('Mcp_OAuth_OrganizationFallback', ['id' => $organizationId])) }}@endif</dd>
							</div>
						</dl>

						<div class="auth-actions-main">
							<button type="submit" class="pb-btn pb-btn--ghost auth-action" name="approval" value="cancel">
								<span data-svg-icon="close" data-svg-size="sm"></span>
								{{ e(tr('Mcp_OAuth_Cancel')) }}
							</button>
							<button type="submit" class="pb-btn auth-action auth-code-action-primary" name="approval" value="approve">
								<span data-svg-icon="check" data-svg-size="sm"></span>
								{{ e(tr('Common_Confirm')) }}
							</button>
						</div>
					</div>
				</form>
			</main>
		</div>
	</body>
</html>
