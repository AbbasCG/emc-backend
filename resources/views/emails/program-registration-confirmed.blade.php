@extends('emails.base')
@section('title', $d['subject'].' — مركز EMC')
@section('head')
@include('emails.program._style')
@endsection
@section('header')
@include('emails.program._header')
@endsection
@section('content')
@include('emails.program._body', ['mailKind' => 'registration'])
@endsection
