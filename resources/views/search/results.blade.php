@extends('layouts.app', ['chromeVariant' => 'modern'])

@section('title', $pageTitle)

@section('content')
    @include('components.torrents.torrents')
@endsection
