<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Subforum "Tin tức Đoàn"
    |--------------------------------------------------------------------------
    |
    | ID của subforum Tin tức Đoàn. Bài viết thuộc subforum này được hiển thị
    | riêng ở trang Tin tức Đoàn nên bị loại khỏi các bảng xếp hạng chung của
    | diễn đàn (mới nhất, xem nhiều nhất, tương tác nhiều nhất).
    |
    | Dùng App\Models\Topic::scopeExcludingNewsSubforum() /
    | scopeInNewsSubforum() thay vì đọc trực tiếp giá trị này.
    |
    */

    'news_subforum_id' => env('FORUM_NEWS_SUBFORUM_ID', 32),

    /*
    |--------------------------------------------------------------------------
    | Tài khoản Đoàn trường
    |--------------------------------------------------------------------------
    |
    | Username của tài khoản Đoàn trường. Yoyo AI tra cứu (chỉ đọc) các bài
    | viết công khai của tài khoản này khi cần trả lời câu hỏi về trường -
    | xem App\Services\SchoolKnowledgeService.
    |
    */

    'school_account' => env('FORUM_SCHOOL_ACCOUNT', 'DoanTruongCBH'),

    /*
    |--------------------------------------------------------------------------
    | Yoyo AI bình luận khen bài viết mới
    |--------------------------------------------------------------------------
    |
    | Khi bật, mỗi bài viết mới (đã được duyệt, không riêng tư) sẽ được Yoyo AI
    | để lại một bình luận khen ngợi / góp ý nhẹ - xem
    | App\Jobs\GeneratePostPraiseComment. Bài của tài khoản Đoàn trường và bài
    | trong subforum Tin tức Đoàn luôn được bỏ qua.
    |
    */

    'ai_praise_comments' => env('FORUM_AI_PRAISE_COMMENTS', true),

    // Số giây chờ trước khi Yoyo AI bình luận, để không có cảm giác máy móc.
    'ai_praise_delay' => (int) env('FORUM_AI_PRAISE_DELAY', 45),
];
