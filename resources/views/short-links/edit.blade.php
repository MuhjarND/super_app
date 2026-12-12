@extends('layouts.app')

@section('title', 'Edit Tautan Pendek')

@section('content')
<div class="container-fluid">
    <h1 class="h3 mt-3 mb-3">Edit tautan pendek</h1>
    @include('admin._alerts')
    <div class="card">
        <div class="card-body">@include('short-links.form')</div>
    </div>
</div>
@endsection
