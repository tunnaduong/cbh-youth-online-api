@php
  $fmt = fn ($value) => number_format((int) ($value ?? 0), 0, ',', '.');
  $displayName = $personal['user']['profile_name'] ?? $recipient->username;
  $activeHour = $personal['most_active_hour'] ?? null;
  $activeHourLabel = $activeHour !== null
    ? str_pad((string) $activeHour, 2, '0', STR_PAD_LEFT) . ':00'
    : 'Chưa rõ';
  $personalMonthLabel = !empty($personal['most_active_month']['month'])
    ? 'Tháng ' . $personal['most_active_month']['month']
    : 'Cả năm ' . $year;
  $communityMonthLabel = !empty($community['busiest_month']['month'])
    ? 'Tháng ' . $community['busiest_month']['month']
    : (string) $year;
  $spotlightPost = $personal['top_post'] ?? ($community['top_post'] ?? null);
  $spotlightIsPersonal = !empty($personal['top_post']);
  $logoUrl = $siteUrl . '/images/logo.png';
@endphp
<!DOCTYPE html>
<html lang="vi">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>Nhìn lại một năm của bạn trên CBH Online tới rồi đây!</title>
</head>
<body style="margin:0;padding:0;background-color:#f3f4f6;font-family:-apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,'Helvetica Neue',Arial,sans-serif;color:#18181b;-webkit-font-smoothing:antialiased;">
  <div style="display:none;max-height:0;overflow:hidden;opacity:0;color:transparent;">
    CBH Wrapped {{ $year }} đã lên sóng: {{ $fmt($personal['messages_sent'] ?? 0) }} tin nhắn, {{ $fmt($personal['total_interactions'] ?? 0) }} lượt tương tác, danh hiệu {{ $personal['persona']['title'] ?? 'Thành viên CBH' }} và hành trình cùng {{ $fmt($community['total_members'] ?? 0) }} thành viên Chuyên Biên Hòa Online.
  </div>

  <table role="presentation" cellpadding="0" cellspacing="0" width="100%" style="background-color:#f3f4f6;padding:24px 12px;">
    <tr>
      <td align="center">
        <table role="presentation" cellpadding="0" cellspacing="0" width="600" style="width:100%;max-width:600px;background-color:#ffffff;border-radius:14px;overflow:hidden;border:1px solid #e5e7eb;box-shadow:0 4px 18px rgba(0,0,0,0.04);">
          <!-- Top Brand Accent Bar (Cloudflare style adapted to CBH green) -->
          <tr>
            <td style="height:4px;background:linear-gradient(90deg,#319527 0%,#10b981 55%,#f59e0b 100%);font-size:0;line-height:0;">&nbsp;</td>
          </tr>

          <!-- Header Brand Row -->
          <tr>
            <td style="padding:20px 28px 10px 28px;">
              <table role="presentation" cellpadding="0" cellspacing="0" width="100%">
                <tr>
                  <td align="left" valign="middle">
                    <a href="{{ $siteUrl }}" style="text-decoration:none;color:#18181b;">
                      <table role="presentation" cellpadding="0" cellspacing="0">
                        <tr>
                          <td valign="middle" style="padding-right:10px;">
                            <img src="{{ $logoUrl }}" alt="CBH Youth Online" width="28" height="28" style="display:block;border-radius:6px;border:0;">
                          </td>
                          <td valign="middle" style="font-size:13px;font-weight:800;letter-spacing:0.8px;color:#18181b;text-transform:uppercase;">
                            CBH YOUTH ONLINE
                          </td>
                        </tr>
                      </table>
                    </a>
                  </td>
                  <td align="right" valign="middle">
                    <span style="display:inline-block;padding:4px 10px;border-radius:999px;background-color:#f0fdf4;border:1px solid #bbf7d0;color:#15803d;font-size:11px;font-weight:700;letter-spacing:0.6px;">
                      WRAPPED {{ $year }}
                    </span>
                  </td>
                </tr>
              </table>
            </td>
          </tr>

          <!-- Hero Emblem & Headline -->
          <tr>
            <td align="center" style="padding:18px 28px 24px 28px;border-bottom:1px solid #f1f5f9;">
              <table role="presentation" cellpadding="0" cellspacing="0" style="margin:0 auto 16px auto;">
                <tr>
                  <td align="center" style="width:84px;height:84px;border-radius:24px;background:linear-gradient(135deg,#0f172a 0%,#1e293b 45%,#319527 100%);box-shadow:0 10px 24px rgba(49,149,39,0.22);vertical-align:middle;">
                    <div style="font-size:24px;font-weight:900;color:#ffffff;letter-spacing:-0.5px;line-height:1.1;">{{ $year }}</div>
                    <div style="font-size:9px;font-weight:700;color:#bbf7d0;letter-spacing:1.4px;text-transform:uppercase;margin-top:3px;">WRAPPED</div>
                  </td>
                </tr>
              </table>

              <h1 style="margin:0 0 10px 0;font-size:22px;line-height:1.3;font-weight:800;color:#18181b;">
                Nhìn lại một năm {{ $year }} của bạn trên CBH Online
              </h1>
              <p style="margin:0;font-size:14px;line-height:1.6;color:#52525b;max-width:480px;">
                Xin chào <strong style="color:#18181b;">{{ $displayName }}</strong>, đây là bức tranh tổng kết năm {{ $year }} của riêng bạn cùng
                <a href="{{ $wrappedUrl }}" style="color:#319527;font-weight:700;text-decoration:underline;">{{ $fmt($community['total_members'] ?? 0) }} thành viên</a>
                trên diễn đàn học sinh Chuyên Biên Hòa Online.
              </p>
            </td>
          </tr>

          <!-- Primary 2-Column Big Stat Grid (Cloudflare Year in Review style) -->
          <tr>
            <td style="padding:26px 24px 10px 24px;">
              <table role="presentation" cellpadding="0" cellspacing="0" width="100%">
                <tr>
                  <!-- Left Column: Personal Stats -->
                  <td width="50%" valign="top" style="padding:0 10px 18px 10px;text-align:center;">
                    <table role="presentation" cellpadding="0" cellspacing="0" width="100%" style="background-color:#f8fafc;border:1px solid #e2e8f0;border-radius:12px;padding:18px 12px;">
                      <tr>
                        <td align="center" style="padding-bottom:14px;">
                          <span style="display:inline-block;width:36px;height:36px;line-height:36px;border-radius:18px;background-color:#dcfce7;color:#15803d;font-size:16px;font-weight:800;">★</span>
                          <div style="margin-top:6px;font-size:11px;font-weight:700;letter-spacing:0.8px;text-transform:uppercase;color:#15803d;">
                            Hoạt động của bạn
                          </div>
                        </td>
                      </tr>
                      <tr>
                        <td align="center" style="padding:6px 0;">
                          <div style="font-size:22px;font-weight:800;color:#319527;line-height:1.15;">{{ $fmt($personal['messages_sent'] ?? 0) }}</div>
                          <div style="font-size:12px;font-weight:600;color:#3f3f46;margin-top:2px;">Tin nhắn đã gửi</div>
                        </td>
                      </tr>
                      <tr>
                        <td align="center" style="padding:8px 0;">
                          <div style="font-size:22px;font-weight:800;color:#319527;line-height:1.15;">{{ $fmt($personal['total_interactions'] ?? 0) }}</div>
                          <div style="font-size:12px;font-weight:600;color:#3f3f46;margin-top:2px;">Tổng lượt tương tác</div>
                        </td>
                      </tr>
                      <tr>
                        <td align="center" style="padding:8px 0;">
                          <div style="font-size:22px;font-weight:800;color:#319527;line-height:1.15;">{{ $fmt($personal['comments_count'] ?? 0) }}</div>
                          <div style="font-size:12px;font-weight:600;color:#3f3f46;margin-top:2px;">Bình luận đã viết</div>
                        </td>
                      </tr>
                      <tr>
                        <td align="center" style="padding:8px 0 2px 0;">
                          <div style="font-size:22px;font-weight:800;color:#319527;line-height:1.15;">{{ $fmt($personal['total_post_views'] ?? 0) }}</div>
                          <div style="font-size:12px;font-weight:600;color:#3f3f46;margin-top:2px;">Lượt xem bài viết</div>
                        </td>
                      </tr>
                    </table>
                  </td>

                  <!-- Right Column: Community Stats -->
                  <td width="50%" valign="top" style="padding:0 10px 18px 10px;text-align:center;">
                    <table role="presentation" cellpadding="0" cellspacing="0" width="100%" style="background-color:#fffaf5;border:1px solid #fed7aa;border-radius:12px;padding:18px 12px;">
                      <tr>
                        <td align="center" style="padding-bottom:14px;">
                          <span style="display:inline-block;width:36px;height:36px;line-height:36px;border-radius:18px;background-color:#ffedd5;color:#ea580c;font-size:16px;font-weight:800;">✦</span>
                          <div style="margin-top:6px;font-size:11px;font-weight:700;letter-spacing:0.8px;text-transform:uppercase;color:#c2410c;">
                            Cộng đồng CBH {{ $year }}
                          </div>
                        </td>
                      </tr>
                      <tr>
                        <td align="center" style="padding:6px 0;">
                          <div style="font-size:22px;font-weight:800;color:#ea580c;line-height:1.15;">{{ $fmt($community['total_messages'] ?? 0) }}</div>
                          <div style="font-size:12px;font-weight:600;color:#3f3f46;margin-top:2px;">Tin nhắn toàn diễn đàn</div>
                        </td>
                      </tr>
                      <tr>
                        <td align="center" style="padding:8px 0;">
                          <div style="font-size:22px;font-weight:800;color:#ea580c;line-height:1.15;">{{ $fmt($community['total_interactions'] ?? 0) }}</div>
                          <div style="font-size:12px;font-weight:600;color:#3f3f46;margin-top:2px;">Tương tác toàn trường</div>
                        </td>
                      </tr>
                      <tr>
                        <td align="center" style="padding:8px 0;">
                          <div style="font-size:22px;font-weight:800;color:#ea580c;line-height:1.15;">{{ $fmt($community['total_views'] ?? 0) }}</div>
                          <div style="font-size:12px;font-weight:600;color:#3f3f46;margin-top:2px;">Lượt xem bài viết</div>
                        </td>
                      </tr>
                      <tr>
                        <td align="center" style="padding:8px 0 2px 0;">
                          <div style="font-size:22px;font-weight:800;color:#ea580c;line-height:1.15;">{{ $fmt($examCountdown['days_remaining'] ?? 0) }} ngày</div>
                          <div style="font-size:12px;font-weight:600;color:#3f3f46;margin-top:2px;">{{ $examCountdown['label'] ?? 'Đến kì thi THPTQG 2027' }}</div>
                        </td>
                      </tr>
                    </table>
                  </td>
                </tr>
              </table>
            </td>
          </tr>

          <!-- Secondary 2-Column Highlights Breakdown (matching Top Traffic / Top Threat Locations) -->
          <tr>
            <td style="padding:4px 28px 20px 28px;">
              <table role="presentation" cellpadding="0" cellspacing="0" width="100%">
                <tr>
                  <td width="50%" valign="top" style="padding:8px 10px 8px 0;text-align:center;">
                    <div style="font-size:14px;font-weight:800;color:#319527;margin-bottom:8px;">
                      Dấu ấn cá nhân {{ $year }}
                    </div>
                    <div style="font-size:12px;line-height:1.75;color:#3f3f46;">
                      Danh hiệu: <strong style="color:#18181b;">{{ $personal['persona']['title'] ?? 'Thành viên CBH' }}</strong><br>
                      Tháng năng suất nhất: <strong style="color:#18181b;">{{ $personalMonthLabel }}</strong><br>
                      Khung giờ vàng: <strong style="color:#18181b;">{{ $activeHourLabel }}</strong><br>
                      Xếp hạng tích cực: <strong style="color:#18181b;">Top {{ $personal['top_percent'] ?? 50 }}%</strong>
                      @if(!empty($personal['top_chat_partner']))
                        <br>Cạ cứng chat: <strong style="color:#18181b;">{{ $personal['top_chat_partner']['profile_name'] }} ({{ $fmt($personal['top_chat_partner']['messages_count']) }} tin)</strong>
                      @endif
                    </div>
                  </td>

                  <td width="50%" valign="top" style="padding:8px 0 8px 10px;text-align:center;">
                    <div style="font-size:14px;font-weight:800;color:#ea580c;margin-bottom:8px;">
                      Toàn cảnh CBH {{ $year }}
                    </div>
                    <div style="font-size:12px;line-height:1.75;color:#3f3f46;">
                      Chuyên mục hot nhất: <strong style="color:#18181b;">{{ $community['top_subforum']['name'] ?? 'Diễn đàn CBH' }}</strong><br>
                      Tháng bùng nổ nhất: <strong style="color:#18181b;">{{ $communityMonthLabel }}</strong><br>
                      Kỷ lục cùng online: <strong style="color:#18181b;">{{ $fmt($community['max_online'] ?? 0) }} người</strong><br>
                      Thành viên mới: <strong style="color:#18181b;">+{{ $fmt($community['new_members'] ?? 0) }}</strong><br>
                      Tổng bài viết {{ $year }}: <strong style="color:#18181b;">{{ $fmt($community['total_posts'] ?? 0) }}</strong>
                    </div>
                  </td>
                </tr>
              </table>
            </td>
          </tr>

          <!-- Top Viewed Post Spotlight -->
          @if($spotlightPost)
          <tr>
            <td style="padding:0 28px 22px 28px;">
              <table role="presentation" cellpadding="0" cellspacing="0" width="100%" style="background-color:#0f172a;border-radius:12px;padding:16px 18px;color:#ffffff;">
                <tr>
                  <td>
                    <div style="font-size:10px;font-weight:700;letter-spacing:1.2px;text-transform:uppercase;color:#6ee7b7;margin-bottom:6px;">
                      {{ $spotlightIsPersonal ? 'BÀI VIẾT NHIỀU VIEW NHẤT CỦA BẠN' : 'BÀI VIẾT NHIỀU VIEW NHẤT DIỄN ĐÀN ' . $year }}
                    </div>
                    <div style="font-size:15px;font-weight:700;line-height:1.45;color:#ffffff;margin-bottom:8px;">
                      “{{ $spotlightPost['title'] }}”
                    </div>
                    <div style="font-size:12px;color:#cbd5e1;">
                      <strong style="color:#ffffff;">{{ $fmt($spotlightPost['views_count'] ?? 0) }}</strong> lượt xem
                      &nbsp;•&nbsp;
                      <strong style="color:#ffffff;">{{ $fmt($spotlightPost['upvotes_count'] ?? 0) }}</strong> upvote
                      &nbsp;•&nbsp;
                      <strong style="color:#ffffff;">{{ $fmt($spotlightPost['comments_count'] ?? 0) }}</strong> bình luận
                      &nbsp;&nbsp;
                      <a href="{{ $siteUrl . $spotlightPost['url'] }}" style="color:#6ee7b7;font-weight:700;text-decoration:underline;">Đọc bài viết ↗</a>
                    </div>
                  </td>
                </tr>
              </table>
            </td>
          </tr>
          @endif

          <!-- 2 Side-by-Side CTA Buttons (Cloudflare style) -->
          <tr>
            <td style="padding:0 28px 28px 28px;">
              <table role="presentation" cellpadding="0" cellspacing="0" width="100%">
                <tr>
                  <td width="50%" align="center" style="padding-right:6px;">
                    <a href="{{ $wrappedUrl }}" style="display:block;padding:12px 14px;border-radius:8px;background-color:#319527;color:#ffffff;font-size:13px;font-weight:700;text-decoration:none;text-align:center;">
                      Xem CBH Wrapped {{ $year }}
                    </a>
                  </td>
                  <td width="50%" align="center" style="padding-left:6px;">
                    <a href="{{ $siteUrl }}" style="display:block;padding:12px 14px;border-radius:8px;background-color:#18181b;color:#ffffff;font-size:13px;font-weight:700;text-decoration:none;text-align:center;">
                      Khám phá diễn đàn
                    </a>
                  </td>
                </tr>
              </table>
            </td>
          </tr>

          <!-- Footer -->
          <tr>
            <td align="center" style="padding:18px 28px 22px 28px;background-color:#f9fafb;border-top:1px solid #e5e7eb;font-size:11px;line-height:1.6;color:#71717a;">
              <strong style="color:#3f3f46;">CBH Youth Online</strong> — Diễn đàn học sinh Trường THPT Chuyên Biên Hòa<br>
              Bạn nhận được email này vì đã đăng ký tài khoản tại chuyenbienhoa.com.<br>
              <a href="{{ $unsubscribeUrl }}" style="color:#319527;text-decoration:underline;">Hủy đăng ký nhận bản tin</a>
              &nbsp;•&nbsp;
              <a href="{{ $wrappedUrl }}" style="color:#52525b;text-decoration:underline;">cbh.onl/wrapped</a>
            </td>
          </tr>
        </table>
      </td>
    </tr>
  </table>
</body>
</html>
