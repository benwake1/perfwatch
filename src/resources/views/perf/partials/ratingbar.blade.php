{{-- Good / needs improvement / poor bar. Needs $g, $ni, $p (percentages). Hatching and the label mean colour isn't the only cue. --}}
@php $txt = round($g).'% good, '.round($ni).'% needs improvement, '.round($p).'% poor'; @endphp
<span class="minibar" role="img" aria-label="{{ $txt }}" title="{{ $txt }}">@if ($g > 0)<span class="g" style="width:{{ $g }}%"></span>@endif @if ($ni > 0)<span class="n" style="width:{{ $ni }}%"></span>@endif @if ($p > 0)<span class="p" style="width:{{ $p }}%"></span>@endif</span>
