{{-- © 2026 Mark Kats. Все права защищены. Копирование и переработка запрещены. --}}
@extends('layouts.base')

@section('title', t('Mcp_Access_Title'))
@section('body_class', 'mcp-access-page')
@section('no_center', true)

@push('head')
	<meta name="csrf-token" content="{{ csrf_token() }}">
	<link rel="stylesheet" href="{{ asset_ver('css/shared_ui.css', (string) @filemtime(public_path('css/shared_ui.css'))) }}">
	<link rel="stylesheet" href="{{ asset_ver('css/components/profile_cards.css', (string) @filemtime(public_path('css/components/profile_cards.css'))) }}">
	<link rel="stylesheet" href="{{ asset_ver('css/components/mcp_access.css', (string) @filemtime(public_path('css/components/mcp_access.css'))) }}">
	<link rel="stylesheet" href="{{ asset_ver('css/components/mcp-api-surface.css', (string) @filemtime(public_path('css/components/mcp-api-surface.css'))) }}">
@endpush

@section('content')
	<div
		class="page-wrap shd-content-stack mcp-api-surface mcp-api-surface--mcp-access"
		id="mcp-api-access-app"
		data-mcp-api-access-app
		data-mcp-api-access-mode="mcp-access"
		data-mcp-api-access-bootstrap-id="mcp-api-access-vue-bootstrap"
		data-mcp-api-access-ready="0"
	></div>
	<script id="mcp-api-access-vue-bootstrap" type="application/json" nonce="{{ csp_nonce() }}">{!! json_encode($mcpApiBootstrap ?? [], JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE) !!}</script>
	@include('partials.page_footer')
@endsection

@push('scripts')
	@moduleVite('mcp-plugin', 'mcp-api-access/main.js')
@endpush
