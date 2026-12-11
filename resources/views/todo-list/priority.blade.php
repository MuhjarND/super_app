@php($style = $task->priority_style)
<span class="badge" style="background:{{ $style['background'] }};color:{{ $style['text'] }}">{{ $style['label'] }}</span>
