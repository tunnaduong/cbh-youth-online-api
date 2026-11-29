<x-mail::message>
# Có confession mới #{{ $confession->id }}

**Chủ đề:** {{ $categoryLabel }}
<br>**Người gửi:** {{ $senderLabel }}
<br>**Nền tảng:** {{ $platformLabel }}
<br>**Thời gian:** {{ $confession->created_at?->timezone('Asia/Ho_Chi_Minh')->format('H:i d/m/Y') }}

<x-mail::panel>
{!! nl2br(e($confession->content)) !!}
</x-mail::panel>

@if (!empty($imageUrls))
**Ảnh đính kèm ({{ count($imageUrls) }}):**

@foreach ($imageUrls as $i => $url)
- [Ảnh {{ $i + 1 }}]({{ $url }})
@endforeach
@endif

<x-mail::button :url="$adminUrl">
Duyệt confession trong trang quản trị
</x-mail::button>

CYO - Diễn đàn học sinh Chuyên Biên Hòa.
</x-mail::message>
