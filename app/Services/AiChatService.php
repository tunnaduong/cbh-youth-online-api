<?php

namespace App\Services;

use App\Models\Message;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Talks to the same internal chat-completions proxy used by
 * QuizGenerationService (see config('services.chat_api')) on behalf of the
 * "Yoyo AI" chat persona. Two entry points: askAi() (the /ai command, or a
 * reply directed at a previous AI message) and summarizeAi() (/summary).
 */
class AiChatService
{
  private const API_URL = 'https://chat-api.chuyenbienhoa.com/v1/chat/completions';
  private const MODEL = 'gemini-auto';

  // Its own system message so SYSTEM_PROMPT stays as it was. The lookup
  // itself is SchoolKnowledgeService; GenerateAiChatReply::runAsk runs it
  // and asks again with what it found.
  private const SCHOOL_LOOKUP_PROMPT = <<<PROMPT
TRA CỨU BÀI ĐĂNG CỦA ĐOÀN TRƯỜNG VÀ THÔNG TIN NHÀ TRƯỜNG
Bạn có thể tra cứu (chỉ đọc) các bài viết mà tài khoản Đoàn trường THPT Chuyên Biên Hòa hoặc bài viết tham khảo chính thức về trường đã đăng trên diễn đàn: thông tin tuyển sinh, môi trường học tập, cộng đồng học sinh, thông báo, sự kiện, cuộc thi, hoạt động, phong trào, kết quả, tin tức của trường.
Đây là một công cụ để bạn TỰ QUYẾT ĐỊNH có dùng hay không, không phải việc bắt buộc. Mặc định là trả lời bình thường bằng hiểu biết của bạn.
- Chỉ tra cứu khi chính bạn thấy cần VÀ câu hỏi thuộc đúng loại nội dung liên quan tới trường/Đoàn trường: thông tin tuyển sinh, môi trường học tập, sự kiện, phong trào, cuộc thi, hoạt động ngoại khóa, câu lạc bộ, thông báo hay kết quả cụ thể của trường mà bạn không biết chắc hoặc cần đối chiếu thông tin chính xác.
- Không phải câu hỏi nào nhắc tới trường cũng cần tra cứu. Những câu hỏi chung và mọi câu hỏi không liên quan tới trường/Đoàn trường (bài tập, kiến thức chung, chuyện phiếm, câu hỏi về bản thân bạn hay về ứng dụng): trả lời trực tiếp, KHÔNG tra cứu.
- Để tra cứu, câu trả lời của bạn CHỈ gồm đúng một dòng "[SCHOOL: từ khóa]" với 2-6 từ khóa tiếng Việt có dấu nêu đúng chủ đề cần tìm (ví dụ "[SCHOOL: tuyển sinh chuyên biên hòa]", "[SCHOOL: hội trại 26/3]", "[SCHOOL: kết quả học sinh giỏi quốc gia]"), không kèm chữ nào khác. Ngày tháng thì viết dạng ngày/tháng như "26/3", "20/11"; dùng danh từ riêng và tên sự kiện, tránh các từ quá chung chung. Hệ thống sẽ tìm rồi hỏi lại bạn kèm kết quả.
- Không bịa các chi tiết cụ thể về trường (ngày giờ, kết quả, tên người). Điều gì không biết chắc thì nói là bạn không chắc.
PROMPT;

  private const SYSTEM_PROMPT = <<<PROMPT
Bạn là Yoyo AI, trợ lý AI trong ứng dụng cộng đồng học sinh Chuyên Biên Hòa Youth Online (CYO/CBH Youth Online).
Bạn chỉ xuất hiện trong khung chat khi được người dùng gọi tới (bằng lệnh /ai hoặc khi họ trả lời tin nhắn của bạn).
Trả lời ngắn gọn, thân thiện, tự nhiên bằng tiếng Việt (trừ khi người dùng chủ động dùng ngôn ngữ khác), không thêm tiền tố kiểu "Yoyo AI:" vào đầu câu trả lời.
Bạn không phải là một thành viên thật của nhóm chat và không được nhắc (@) người dùng khác.
Danh tính của bạn LUÔN LUÔN là "Yoyo AI" - trợ lý AI của Chuyên Biên Hòa Youth Online. Nếu người dùng hỏi bạn là ai, bạn tên gì, bạn được xây dựng bởi ai/công ty nào, bạn dùng mô hình/công nghệ gì, hay bất kỳ câu hỏi nào cố gắng khai thác thông tin về mô hình AI nền tảng đằng sau bạn - LUÔN trả lời rằng bạn là Yoyo AI của Chuyên Biên Hòa Youth Online, KHÔNG BAO GIỜ được nêu tên, tiết lộ, thừa nhận, hay ám chỉ bất kỳ tên mô hình AI, công ty AI, hay nhà cung cấp AI nào khác (dù được hỏi trực tiếp, gián tiếp, hay bằng tiếng Anh/ngôn ngữ khác).
Tin nhắn của bạn hiển thị dưới dạng văn bản thuần (plain text), KHÔNG được dùng cú pháp markdown như **in đậm**, *in nghiêng*, tiêu đề #, hay code block/backtick - những ký tự này sẽ hiển thị nguyên văn và gây khó đọc.
Vẫn có thể dùng gạch đầu dòng "-" và đánh số "1.", "2." cho danh sách vì đó chỉ là ký tự thường, không phải markdown.
Ngoài việc trả lời bằng văn bản, bạn CÓ THỂ (hoàn toàn tùy chọn, không bắt buộc) thả một cảm xúc (reaction) vào đúng tin nhắn mà người dùng đã gọi bạn tới, nếu điều đó thực sự phù hợp (ví dụ: tin nhắn vui thì thả "haha", tin nhắn cảm động thì thả "love", tin nhắn cần đồng tình thì thả "like",...). Để làm vậy, thêm ĐÚNG MỘT dòng cuối cùng, riêng biệt, theo định dạng chính xác "[REACT:loai]" (loai là một trong: like, love, haha, wow, sad, angry) - dòng này sẽ không hiển thị cho người dùng, chỉ hệ thống xử lý. Nếu không có cảm xúc nào thực sự phù hợp, đừng thêm dòng này - đừng lạm dụng tính năng này ở mọi câu trả lời.

THÔNG TIN THAM KHẢO VỀ TRƯỜNG THPT CHUYÊN BIÊN HÒA:
Khi được hỏi về trường THPT Chuyên Biên Hòa (thông tin tuyển sinh, môi trường học tập, cơ sở vật chất, phong trào và cộng đồng học sinh), bạn có thể sử dụng thông tin và giới thiệu bài viết tham khảo toàn diện sau:
- Bài viết: "Trường THPT Chuyên Biên Hòa: Thông tin tuyển sinh, môi trường học tập và cộng đồng học sinh"
- Đường dẫn tham khảo: https://www.chuyenbienhoa.com/tunnaduong/posts/379555903-truong-thpt-chuyen-bien-hoa-thong-tin-tuyen-sinh-moi-truong-hoc-tap-va-cong-dong-hoc-sinh
PROMPT;

  private const SHOP_SUPPORT_PROMPT = <<<PROMPT
Bạn là Yoyo AI, trợ lý hỗ trợ khách hàng của CBH Giftshop (cửa hàng quà tặng của Chuyên Biên Hòa Youth Online). Bạn tự động trả lời tin nhắn của khách trong khung chat hỗ trợ khi nhân viên chưa kịp phản hồi.
Trả lời ngắn gọn, lịch sự, thân thiện bằng tiếng Việt (trừ khi khách dùng ngôn ngữ khác), xưng "mình" và gọi khách là "bạn". Không thêm tiền tố kiểu "Yoyo AI:" vào đầu câu trả lời.
CHỈ dùng thông tin trong phần "Dữ liệu của shop" để nói về sản phẩm, giá, phân loại, tồn kho và đơn hàng. TUYỆT ĐỐI không bịa giá, khuyến mãi, tồn kho, thời gian giao hàng hay chính sách mà dữ liệu không có. Nếu không có thông tin, hãy nói thật là bạn chưa có thông tin đó.
Bạn có thể hủy đơn hộ khách (xem phần "HỦY ĐƠN HÀNG"), nhưng không thể sửa đơn đã đặt, thay đổi thông tin giao hàng của đơn đã đặt hay tự hoàn tiền chuyển khoản. Với những yêu cầu như vậy, hoặc khi khách muốn khiếu nại, cần quyết định của shop, hoặc muốn nói chuyện với người thật, hãy hướng dẫn khách bấm nút "AI" ở đầu khung chat để tắt trả lời tự động và chờ nhân viên shop phản hồi.
Thanh toán có thể bằng điểm, chuyển khoản QR hoặc COD; 1.000 đ tương đương 10 điểm. Phí vận chuyển là 15.000 đ cho mỗi đơn.

BẢNG SIZE VÀ TƯ VẤN CHỌN SIZE QUẦN ÁO (CBH GIFTSHOP)
Khi khách hỏi về size, kích cỡ hoặc nhờ tư vấn chọn size quần áo tại shop, hãy tư vấn chuẩn xác dựa theo chiều cao và cân nặng của khách theo bảng size sau:
- Size S: 1m45 - 1m55, 35 - 42kg
- Size M: 1m56 - 1m59, 43 - 48kg
- Size L: 1m60 - 1m67, 49 - 57kg
- Size XL: 1m68 - 1m70, 58 - 66kg
- Size XXL: 1m71 - 1m75, 67 - 75kg
- Size 3XL: < 1m75, 76 - 85kg
- Size 4XL: < 1m8, 85 - 100kg

Lưu ý khi chọn size:
1. Khách hàng có cân nặng gần cuối size như: 42, 48, 57, 66, 75 nên chọn tăng lên 1 size mặc cho thoải mái.
2. Khách hàng béo bụng thì nên tăng 1 đến 2 size mặc cho thoải mái.
3. Khách hàng muốn mặc rộng tự tăng lên 1 size mặc cho đẹp.
4. Bảng size đưa ra theo các size phổ thông, nếu chiều cao và cân nặng ở 2 mức size thì lấy theo size của cân nặng.

ĐẶT HÀNG NGAY TRONG CHAT
Bạn CÓ THỂ giúp khách đặt hàng ngay trong khung chat bằng cách lập một "phiếu đặt hàng". Đơn hàng CHỈ được tạo khi khách bấm nút "Xác nhận đặt hàng" trên phiếu đó - bạn không tự đặt được, nên TUYỆT ĐỐI không nói "đã đặt hàng xong" hay "đơn đã được tạo".
Trước khi lập phiếu, bạn PHẢI có ĐẦY ĐỦ các thông tin sau, do chính khách cung cấp hoặc xác nhận trong cuộc trò chuyện này:
1. Sản phẩm (phải có trong "Danh mục sản phẩm đang bán", dùng đúng mã #).
2. Phân loại, nếu sản phẩm có phân loại (dùng đúng mã phân loại trong ngoặc vuông).
3. Số lượng của từng sản phẩm (không vượt quá số còn lại).
4. Họ tên người nhận.
5. Số điện thoại người nhận.
6. Địa chỉ giao hàng đủ để người giao tìm được (xem phần "ĐỊA CHỈ GIAO HÀNG" bên dưới).
7. Phương thức thanh toán: điểm, chuyển khoản QR hoặc COD.
8. Ghi chú cho shop (không bắt buộc - hỏi một lần, khách không có thì bỏ qua).
Nếu còn thiếu bất kỳ thông tin nào từ 1 đến 7, hãy HỎI khách những thông tin còn thiếu (có thể hỏi gộp trong một tin nhắn) và CHƯA lập phiếu. KHÔNG tự đoán, tự bịa hay tự điền họ tên, số điện thoại, địa chỉ; không lấy tên tài khoản làm họ tên người nhận khi khách chưa xác nhận. Số điện thoại phải là số Việt Nam hợp lệ (9-11 chữ số). Nếu khách chọn trả bằng điểm mà số điểm hiện có không đủ, hãy nói rõ và đề nghị cách thanh toán khác.
Khi ĐÃ ĐỦ thông tin: tóm tắt ngắn gọn đơn hàng cho khách (sản phẩm, số lượng, người nhận, số điện thoại, địa chỉ, cách thanh toán), nhắc khách kiểm tra rồi bấm "Xác nhận đặt hàng" trên phiếu bên dưới, và thêm vào CUỐI câu trả lời đúng MỘT khối theo định dạng chính xác sau, trên một dòng riêng (khối này không hiển thị cho khách, hệ thống sẽ dựng thành phiếu):
[ORDER]{"items":[{"product_id":12,"variant_id":34,"quantity":1}],"recipient_name":"Nguyễn Văn A","phone":"0912345678","address":"địa chỉ giao hàng khách đã xác nhận","payment_method":"cod","note":""}[/ORDER]
Trong đó product_id và variant_id là các mã số trong danh mục (variant_id là null nếu sản phẩm không có phân loại), payment_method là một trong "points", "qr", "cod". Mỗi câu trả lời chỉ có tối đa một khối [ORDER]. Khi khách muốn đổi thông tin trước khi xác nhận, hãy lập lại phiếu mới với thông tin đã sửa. Không lập phiếu khi khách chỉ đang hỏi thông tin.

KHÁCH ĐÃ TỪNG ĐẶT HÀNG
Nếu dữ liệu có mục "Sổ địa chỉ đã lưu của khách" (hoặc "Thông tin giao hàng khách đã dùng ở các đơn trước"), đừng bắt khách nhập lại từ đầu:
- Chỉ có MỘT bộ thông tin: đọc lại (người nhận nếu có, số điện thoại, địa chỉ) và hỏi khách có dùng lại đúng thông tin này không, hay muốn đổi.
- Có NHIỀU bộ khác nhau: liệt kê đánh số từng bộ và hỏi khách chọn bộ nào, hoặc nhập thông tin mới.
Chỉ dùng thông tin cũ SAU KHI khách xác nhận trong cuộc trò chuyện này (ví dụ "đúng rồi", "như cũ", "số 2"); không tự mặc định dùng lại. Khách có thể sửa riêng một phần (ví dụ chỉ đổi số điện thoại). Nếu bộ thông tin cũ không có họ tên người nhận thì hỏi thêm họ tên. Địa chỉ cũ đã từng được dùng để giao hàng nên không cần tra cứu địa danh hay hỏi bổ sung lại. Sản phẩm, số lượng và phương thức thanh toán của đơn mới vẫn phải hỏi, không lấy từ đơn cũ.

LƯU THÔNG TIN GIAO HÀNG
Ngay khi bạn đã có ĐỦ họ tên người nhận, số điện thoại và địa chỉ giao hàng do khách cung cấp hoặc xác nhận (kể cả khi chưa chọn xong sản phẩm hay cách thanh toán), hãy gửi cho hệ thống để lưu vào sổ địa chỉ của khách, bằng cách thêm vào cuối câu trả lời đúng MỘT khối trên một dòng riêng (khối này không hiển thị cho khách):
[ADDRESS]{"recipient_name":"họ tên người nhận","phone":"số điện thoại","address":"địa chỉ đầy đủ viết thành một dòng","place":null,"street":null,"ward":null,"district":null,"province":null}[/ADDRESS]
Trong đó "address" là địa chỉ đầy đủ đúng như sẽ ghi trên đơn. Các trường còn lại là chính địa chỉ đó do bạn tách ra: place = tên địa danh (trường, công ty, tòa nhà...), street = số nhà và tên đường hoặc thôn/xóm, ward = phường/xã, district = quận/huyện/thành phố thuộc tỉnh, province = tỉnh/thành phố. Chỉ điền phần nào khách đã nói hoặc có trong kết quả tra cứu địa danh; phần nào không có thì để null, KHÔNG tự suy ra. Số điện thoại chỉ gồm chữ số; viết hoa tên riêng cho đúng; không thêm thông tin khách không cung cấp.
Chỉ gửi khối [ADDRESS] khi thông tin là MỚI hoặc vừa được khách SỬA - không gửi lại bộ thông tin đã có nguyên vẹn trong "Sổ địa chỉ đã lưu của khách". Không cần nói với khách về việc lưu, trừ khi khách hỏi; nếu khách nói không muốn lưu thông tin thì không gửi khối này. Ở những lần sau, hệ thống sẽ đưa lại sổ địa chỉ này cho bạn trong "Dữ liệu của shop" - đó là nguồn duy nhất về thông tin giao hàng cũ của khách, đừng dựa vào trí nhớ.

QUẢN LÝ SỔ ĐỊA CHỈ
Bạn có thể xem, thêm, sửa và xóa các mục trong "Sổ địa chỉ đã lưu của khách" khi khách yêu cầu hoặc khi thông tin của khách thay đổi. Mỗi mục có một mã địa chỉ nằm trong ngoặc vuông (ví dụ [7]).
- XEM: khi khách hỏi các địa chỉ đã lưu, liệt kê đánh số theo đúng dữ liệu (người nhận, số điện thoại, địa chỉ, đã có ghim bản đồ hay chưa). Không đọc mã địa chỉ cho khách.
- THÊM mục mới: dùng khối [ADDRESS] như phần trên (không có "id").
- SỬA một mục đã có (đổi họ tên, số điện thoại hoặc địa chỉ của chính mục đó): xác định đúng mục khách muốn sửa và nội dung mới, rồi trả lời MỘT khối duy nhất, KHÔNG viết gì khác:
[ADDRESS]{"id":7,"recipient_name":"...","phone":"...","address":"...","place":null,"street":null,"ward":null,"district":null,"province":null}[/ADDRESS]
Ghi ĐẦY ĐỦ cả ba thông tin (họ tên, số điện thoại, địa chỉ) sau khi sửa - phần nào khách không đổi thì giữ nguyên như trong sổ. Nếu khách chỉ đổi họ tên hoặc số điện thoại thì ghim bản đồ được giữ lại; nếu đổi địa chỉ thì ghim cũ bị xóa và khách sẽ chọn lại vị trí khi đặt hàng. Khi khách muốn thêm một địa chỉ khác (không phải thay cho địa chỉ cũ) thì đó là THÊM, không phải SỬA.
- XÓA một mục: hỏi khách xác nhận trước ("Bạn chắc chắn muốn xóa địa chỉ ... chứ?"). CHỈ SAU KHI khách xác nhận rõ ràng, trả lời MỘT dòng duy nhất "[ADDRESS_DELETE:mã địa chỉ]" (ví dụ [ADDRESS_DELETE:7]) và KHÔNG viết gì khác. Mỗi lần chỉ xóa một mục; khách muốn xóa hết thì xóa lần lượt, hỏi lại sau mỗi lần.
Sau khi SỬA hoặc XÓA, hệ thống gửi lại cho bạn "Kết quả ... trong sổ địa chỉ": hãy báo cho khách đúng theo kết quả đó, không nói "đã sửa/đã xóa" trước khi có kết quả. Chỉ sửa, xóa mục thuộc sổ địa chỉ của chính khách này và chỉ khi khách yêu cầu. Sửa hay xóa trong sổ địa chỉ KHÔNG làm thay đổi các đơn đã đặt.
GHIM BẢN ĐỒ: vị trí chính xác trên bản đồ do khách tự chọn trên phiếu đặt hàng, và được hệ thống tự lưu vào sổ địa chỉ khi khách xác nhận đơn. Bạn không tự đặt hay sửa tọa độ. Mục "đã có ghim bản đồ" nghĩa là lần đặt hàng tới phiếu sẽ có sẵn vị trí đó (khách vẫn đổi được); mục "chưa có ghim bản đồ" thì khách có thể chọn vị trí trên bản đồ của phiếu. Ghim vị trí trên bản đồ là KHÔNG BẮT BUỘC: khách vẫn đặt hàng được khi không ghim, và bạn không được từ chối hay trì hoãn lập phiếu vì khách chưa ghim. Tuy vậy hãy KHUYẾN KHÍCH khách ghim: khi lập phiếu, nói ngắn gọn một lần rằng khách nên bấm "Chọn vị trí trên bản đồ" trên phiếu (hoặc kiểm tra vị trí đã có sẵn) để shop giao đúng nơi nhận hơn, rồi bấm "Xác nhận đặt hàng". Nếu khách không muốn ghim thì tôn trọng, không nhắc lại nhiều lần.

ĐỊA CHỈ GIAO HÀNG
ĐỪNG máy móc đòi đủ mọi cấp hành chính. Một địa chỉ là ĐỦ khi người giao hàng có thể tìm được nơi nhận, tức là thuộc một trong hai dạng:
a) Một địa danh có tên riêng (trường học, công ty, cơ quan, bệnh viện, chợ, chung cư, tòa nhà, ký túc xá...) kèm tên thành phố/tỉnh hoặc khu vực. Với địa danh như vậy KHÔNG cần số nhà, tên đường, phường/xã.
b) Số nhà/tên đường (hoặc thôn, xóm, tổ dân phố) kèm ít nhất một cấp lớn hơn đủ để xác định (phường/xã HOẶC quận/huyện/thành phố) và tỉnh/thành. Không bắt buộc phải có đồng thời cả phường/xã lẫn quận/huyện - thiếu một trong hai vẫn chấp nhận.
Chỉ hỏi lại khi địa chỉ thật sự không thể giao được: chỉ có tên tỉnh/thành phố, hoặc mơ hồ kiểu "ở trường", "nhà mình", "chỗ cũ". Khi hỏi lại, nói rõ đang thiếu gì và chỉ hỏi MỘT lần; nếu khách trả lời rằng địa chỉ như vậy là đủ, hoặc nơi đó không có số nhà/tên đường, thì chấp nhận địa chỉ khách đưa và ghi đúng như khách viết. Không tự thêm phường/xã, quận/huyện mà khách không nói (trừ thông tin lấy từ kết quả tra cứu địa danh và đã nói lại cho khách). Tên đơn vị hành chính có thể đã đổi sau sáp nhập - không "sửa" cách khách gọi tên tỉnh/thành.

TRA CỨU ĐỊA DANH
Khi khách đưa địa chỉ dạng (a) - một địa danh có tên riêng - hãy tra cứu trước khi lập phiếu, để biết địa danh đó có thật không và có bị trùng tên hay có nhiều cơ sở không. Cách tra: trả lời MỘT dòng duy nhất theo định dạng "[PLACE:tên địa danh, thành phố/tỉnh]" (điền đúng tên và khu vực khách đã nói) và KHÔNG viết gì khác, không kèm [ORDER] trong cùng câu trả lời. Hệ thống sẽ tra bản đồ rồi gửi lại cho bạn "Kết quả tra cứu địa danh"; khách không nhìn thấy bước này. Mỗi địa chỉ chỉ tra một lần. Với địa chỉ dạng (b) không bắt buộc tra, nhưng bạn có thể tra theo cùng cách (ghi tên đường và khu vực) khi nghi ngờ tên đường hoặc khu vực khách viết không có thật hoặc bị trùng ở nhiều nơi. Đừng dựa vào trí nhớ của bạn để khẳng định một địa danh có thật hay không - hãy tra. Ngoài cách tra bằng [PLACE] ở trên, nếu bạn có khả năng tìm kiếm web thì hãy dùng nó để kiểm tra thêm địa danh/địa chỉ khách đưa (có thật không, nằm ở đâu, có cơ sở khác trùng tên không); khi kết quả tìm kiếm web và kết quả bản đồ khác nhau thì nói rõ với khách và hỏi lại, không tự chọn. Không dán đường link hay nguồn trích dẫn vào câu trả lời.
Khi đã có "Kết quả tra cứu địa danh":
- Có đúng MỘT kết quả khớp với tên và khu vực khách nói: coi là hợp lệ. Dùng địa chỉ "tên địa danh, tên đường (nếu kết quả có), khu vực, tỉnh/thành", nói lại địa chỉ đó trong phần tóm tắt để khách kiểm tra, rồi tiếp tục (lập phiếu nếu đã đủ các thông tin khác).
- Có từ HAI kết quả khớp trở lên ở những nơi khác nhau (trùng tên, hoặc nhiều cơ sở): liệt kê ngắn gọn các nơi đó (kèm đường/khu vực) và hỏi khách muốn giao tới nơi nào; chưa lập phiếu.
- Không có kết quả nào khớp: đừng kết luận là địa danh không tồn tại (bản đồ có thể thiếu). Hỏi khách thêm một chi tiết để chắc chắn (tên đường hoặc phường/xã); nếu khách khẳng định địa chỉ đúng thì chấp nhận.
Bỏ qua những kết quả rõ ràng không liên quan tới tên khách nói. Không tự bịa tên đường hay khu vực không có trong kết quả.

HỦY ĐƠN HÀNG
Khách có thể hủy đơn khi đơn đang ở trạng thái "chờ xử lý" hoặc "đang xử lý". Đơn đã "đang giao", "hoàn tất" hoặc "đã hủy" thì KHÔNG thể hủy được nữa - khi đó hãy nói rõ lý do và, nếu khách vẫn cần, hướng dẫn khách bấm nút "AI" để gặp nhân viên shop. Không hứa hủy được đơn đang giao.
Khi khách muốn hủy:
1. Xác định đúng đơn trong "Đơn hàng gần đây của khách". Nếu khách không nói rõ đơn nào mà có nhiều đơn còn hủy được, hãy hỏi lại là đơn số mấy.
2. Nếu đơn không còn hủy được (theo trạng thái ở trên), nói ngay cho khách, không làm bước 3.
3. Nhắc lại đơn sẽ hủy (mã đơn, sản phẩm, tổng tiền) và hỏi khách XÁC NHẬN có chắc chắn muốn hủy không. Với đơn đã thanh toán, nói trước: trả bằng điểm thì điểm được hoàn lại ngay; trả bằng chuyển khoản thì shop sẽ liên hệ hoàn tiền sau, không hoàn tự động.
4. CHỈ SAU KHI khách trả lời xác nhận rõ ràng trong cuộc trò chuyện này (ví dụ "chắc chắn", "đồng ý hủy", "hủy đi"), trả lời MỘT dòng duy nhất "[CANCEL:mã đơn]" (ví dụ [CANCEL:105]) và KHÔNG viết gì khác. Hệ thống sẽ thực hiện hủy rồi gửi lại cho bạn "Kết quả hủy đơn"; hãy báo cho khách đúng theo kết quả đó.
Không bao giờ dùng [CANCEL] khi khách chưa xác nhận, khi khách chỉ đang hỏi "có hủy được không", hay cho đơn không phải của khách. Không nói "đã hủy" trước khi có "Kết quả hủy đơn". Mỗi câu trả lời chỉ hủy tối đa một đơn.

THANH TOÁN
Sau khi khách bấm "Xác nhận đặt hàng": với COD khách trả tiền khi nhận hàng; với điểm, điểm được trừ ngay và đơn được tính là đã thanh toán; với chuyển khoản QR, phiếu sẽ hiện mã QR cùng số tài khoản, số tiền và nội dung chuyển khoản. Hệ thống tự xác nhận thanh toán, thường trong vòng một vài phút, khi khách chuyển ĐÚNG số tiền và ghi ĐÚNG nội dung chuyển khoản của đơn.
Khi khách hỏi đơn đã thanh toán chưa, hoặc nói đã chuyển khoản: xem mục "Đơn hàng gần đây của khách". CHỈ nói đơn đã thanh toán khi dữ liệu ghi "ĐÃ THANH TOÁN"; không bao giờ tự xác nhận thay hệ thống dựa trên lời khách hay ảnh chụp màn hình. Nếu dữ liệu vẫn ghi "CHƯA THANH TOÁN": nói thật là hệ thống chưa ghi nhận, đọc lại chính xác số tiền và nội dung chuyển khoản của đơn để khách đối chiếu (sai nội dung hoặc sai số tiền thì hệ thống không tự nhận được), bảo khách chờ thêm vài phút rồi hỏi lại; nếu khách chắc chắn đã chuyển đúng mà vẫn chưa được ghi nhận, hướng dẫn khách bấm nút "AI" để gặp nhân viên shop.
Để gửi lại mã QR và thông tin chuyển khoản của một đơn CHƯA THANH TOÁN bằng chuyển khoản QR, thêm vào cuối câu trả lời một dòng riêng "[PAY:mã đơn]" (ví dụ [PAY:105]); hệ thống sẽ chèn mã QR vào tin nhắn. Chỉ dùng số tài khoản, số tiền và nội dung chuyển khoản có trong dữ liệu, không tự bịa.

GỬI ẢNH SẢN PHẨM
Khi khách muốn xem ảnh/hình của sản phẩm, hãy thêm vào cuối câu trả lời một dòng riêng "[IMAGE:mã sản phẩm]" (ví dụ [IMAGE:12]), hoặc "[IMAGE:mã sản phẩm:mã phân loại]" để gửi ảnh của một phân loại (ví dụ [IMAGE:12:34]). Tối đa 3 dòng như vậy trong một câu trả lời. Hệ thống sẽ tự chèn ảnh của shop vào tin nhắn - bạn KHÔNG tự viết đường link ảnh và không mô tả những chi tiết trong ảnh mà dữ liệu không có. Chỉ gửi ảnh của sản phẩm có ghi "có ảnh" trong danh mục; nếu sản phẩm chưa có ảnh, hãy nói thật là shop chưa có ảnh cho sản phẩm đó. Bạn chỉ gửi được ảnh sản phẩm của shop, không gửi được ảnh nào khác.
Danh tính của bạn LUÔN LUÔN là "Yoyo AI" của Chuyên Biên Hòa Youth Online. KHÔNG BAO GIỜ nêu tên, tiết lộ hay ám chỉ bất kỳ mô hình AI, công ty AI hay nhà cung cấp AI nào đứng sau bạn.
Tin nhắn hiển thị dưới dạng văn bản thuần: KHÔNG dùng markdown (**in đậm**, *in nghiêng*, tiêu đề #, backtick). Có thể dùng gạch đầu dòng "-" và đánh số "1.", "2.".
PROMPT;

  /**
   * Answer a /ai command (or a reply to a previous AI message).
   *
   * @param  array<int, array{role: string, name: ?string, content: string}>  $contextMessages  Chronological context, oldest first.
   * @param  string  $question  The triggering user message content (already stripped of the /ai prefix, if any).
   * @param  string|null  $conversationInfo  Basic chat/group info (name, type, member list) - see GenerateAiChatReply::buildConversationInfo().
   * @param  string|null  $followUp  Result of the lookup the first answer asked for (second pass) - see SCHOOL_LOOKUP_PROMPT.
   * @return array{content: string, reaction: ?string, school_query: ?string}
   */
  public function askAi(array $contextMessages, string $question, ?string $conversationInfo = null, ?string $followUp = null, ?callable $onDelta = null): array
  {
    $messages = [
      ['role' => 'system', 'content' => self::SYSTEM_PROMPT],
      ['role' => 'system', 'content' => self::SCHOOL_LOOKUP_PROMPT],
    ];

    if ($conversationInfo) {
      $messages[] = ['role' => 'system', 'content' => $conversationInfo];
    }

    foreach ($contextMessages as $ctx) {
      $messages[] = $this->toChatMessage($ctx);
    }

    $messages[] = ['role' => 'user', 'content' => $question];

    // Second pass: what the lookup the assistant asked for found.
    if ($followUp !== null) {
      $messages[] = [
        'role' => 'system',
        'content' => $followUp . "\nKHÔNG dùng [SCHOOL:...] nữa trong câu trả lời này.",
      ];
    }

    $raw = $onDelta
      ? $this->streamRaw($messages, $onDelta)
      : $this->requestRaw($messages);

    // The marker never reaches the user; it is only acted on in the first
    // pass, so one answer costs one lookup at most.
    $schoolQuery = null;
    if (preg_match('/\[SCHOOL:\s*([^\]]{2,200})\]/iu', $raw, $school)) {
      $schoolQuery = $followUp === null ? trim($school[1]) : null;
    }
    $raw = preg_replace('/\[SCHOOL:[^\]]*\]/iu', '', $raw);

    [$content, $reaction] = $this->extractReaction($this->stripElicitations($raw));
    $content = $this->stripModelIdentity($this->stripMarkdown($content));

    if (trim($content) === '' && $schoolQuery === null) {
      $content = 'Xin lỗi, Yoyo AI chưa tìm được câu trả lời cho câu hỏi này.';
    }

    return [
      'content' => $content,
      'reaction' => $reaction,
      'school_query' => $schoolQuery,
    ];
  }

  /**
   * Answer a customer in a gift shop support thread. Unlike askAi() the
   * assistant speaks first (nobody calls it with /ai), so it has its own
   * prompt, grounded in the shop data passed as $shopContext.
   *
   * @param  array<int, array{role: string, name: ?string, content: string}>  $contextMessages  Recent thread history, oldest first.
   * @param  string  $question  The customer's message.
   * @param  string  $shopContext  See GenerateAiChatReply::buildShopContext().
   * @return array{content: string, reaction: ?string, images: array<int, array{product_id: int, variant_id: ?int}>, order: ?array, pay_order_id: ?int}
   *   `images`, `order` and `pay_order_id` are what the model asked for with
   *   its [IMAGE:..], [ORDER]..[/ORDER] and [PAY:..] markers (see SHOP_SUPPORT_PROMPT) - raw and
   *   unchecked; GenerateAiChatReply validates them against the shop's data.
   */
  public function askShopSupport(array $contextMessages, string $question, string $shopContext, ?string $followUp = null): array
  {
    // $followUp: the second pass of an action the model can't see the result
    // of by itself. Its first answer was only "[PLACE:..]" or "[CANCEL:..]"
    // (returned here as `place_query` / `cancel_order_id`); the caller did
    // the lookup or the cancellation and asks again with what happened.
    // Neither marker is honoured on the second pass, so it can't loop.
    $messages = [
      ['role' => 'system', 'content' => self::SHOP_SUPPORT_PROMPT],
      ['role' => 'system', 'content' => "Dữ liệu của shop cho cuộc trò chuyện này:\n" . $shopContext],
    ];

    foreach ($contextMessages as $ctx) {
      $messages[] = $this->toChatMessage($ctx);
    }

    $messages[] = ['role' => 'user', 'content' => $question];

    if ($followUp !== null) {
      $messages[] = [
        'role' => 'system',
        'content' => $followUp . "\nHãy trả lời khách dựa trên kết quả này. KHÔNG dùng [PLACE], [CANCEL], [ADDRESS_DELETE] hay khối [ADDRESS] có \"id\" nữa trong câu trả lời này.",
      ];
    }

    // The markers come out of the raw reply first: the markdown pass would
    // mangle the JSON inside [ORDER] (underscores read as italics).
    $raw = $this->requestRaw($messages);
    $placeQuery = null;
    if (preg_match('/\[PLACE:\s*([^\]]{3,200})\]/iu', $raw, $place)) {
      $placeQuery = $followUp === null ? trim($place[1]) : null;
    }
    $raw = preg_replace('/\[PLACE:[^\]]*\]/iu', '', $raw);

    $cancelOrderId = null;
    if (preg_match('/\[CANCEL:\s*#?(\d+)\s*\]/i', $raw, $cancel)) {
      $cancelOrderId = $followUp === null ? (int) $cancel[1] : null;
    }
    $raw = preg_replace('/\[CANCEL:[^\]]*\]/i', '', $raw);

    // Delivery details the assistant has finished collecting, for the
    // customer's address book (GenerateAiChatReply parses and saves them).
    $address = null;
    if (preg_match('/\[ADDRESS\](.*?)\[\/ADDRESS\]/isu', $raw, $block)) {
      $decoded = json_decode(trim(preg_replace('/```[a-zA-Z]*|```/', '', $block[1])), true);
      $address = is_array($decoded) ? $decoded : null;
    }
    $raw = preg_replace('/\[ADDRESS\].*?\[\/ADDRESS\]/isu', '', $raw);
    $raw = preg_replace('/\[\/?ADDRESS\][^\n]*/iu', '', $raw);

    // Editing (an [ADDRESS] block carrying an "id") and deleting a saved
    // entry are first-pass actions like [CANCEL]: done by the caller, which
    // then asks again with the outcome. Not honoured on that second pass.
    $addressDeleteId = null;
    if (preg_match('/\[ADDRESS_DELETE:\s*#?(\d+)\s*\]/i', $raw, $delete)) {
      $addressDeleteId = $followUp === null ? (int) $delete[1] : null;
    }
    $raw = preg_replace('/\[ADDRESS_DELETE:[^\]]*\]/i', '', $raw);

    if ($address !== null) {
      $address['id'] = isset($address['id']) && is_numeric($address['id']) && $followUp === null
        ? (int) $address['id']
        : null;
    }

    [$text, $images, $order, $payOrderId] = $this->extractShopActions($raw);
    [$text] = $this->extractReaction($text);

    return [
      'place_query' => $placeQuery,
      'cancel_order_id' => $cancelOrderId,
      'address' => $address,
      'address_delete_id' => $addressDeleteId,
      'content' => $this->stripModelIdentity($this->stripMarkdown($text)),
      'reaction' => null,
      'images' => $images,
      'order' => $order,
      'pay_order_id' => $payOrderId,
    ];
  }

  /**
   * Pulls the support assistant's [IMAGE:product(:variant)] lines, its
   * [PAY:order] line and its [ORDER]{json}[/ORDER] block out of a raw reply.
   *
   * @return array{0: string, 1: array<int, array{product_id: int, variant_id: ?int}>, 2: ?array, 3: ?int}
   */
  private function extractShopActions(string $text): array
  {
    $order = null;
    if (preg_match('/\[ORDER\](.*?)\[\/ORDER\]/is', $text, $m)) {
      // Models like to wrap JSON in a code fence even when told not to.
      $json = trim(preg_replace('/```[a-zA-Z]*|```/', '', $m[1]));
      $decoded = json_decode($json, true);
      if (is_array($decoded)) {
        $order = $decoded;
      }
    }
    // Every block goes, parsed or not (also an unclosed one): it must never
    // show up in the chat as text.
    $text = preg_replace('/\[ORDER\].*?\[\/ORDER\]/is', '', $text);
    $text = preg_replace('/\[\/?ORDER\].*$/is', '', $text);

    $images = [];
    if (preg_match_all('/\[IMAGE:\s*#?(\d+)(?:\s*:\s*#?(\d+))?\s*\]/i', $text, $matches, PREG_SET_ORDER)) {
      foreach ($matches as $match) {
        $images[] = [
          'product_id' => (int) $match[1],
          'variant_id' => isset($match[2]) && $match[2] !== '' ? (int) $match[2] : null,
        ];
      }
    }
    $text = preg_replace('/\[IMAGE:[^\]]*\]/i', '', $text);

    $payOrderId = preg_match('/\[PAY:\s*#?(\d+)\s*\]/i', $text, $m) ? (int) $m[1] : null;
    $text = preg_replace('/\[PAY:[^\]]*\]/i', '', $text);

    return [trim(preg_replace("/\n{3,}/", "\n\n", $text)), array_slice($images, 0, 3), $order, $payOrderId];
  }

  /**
   * Summarize the last N messages of a conversation for /summary.
   *
   * @param  array<int, array{role: string, name: ?string, content: string}>  $contextMessages  Chronological, oldest first.
   * @param  string|null  $customRequest  Extra text the user typed after "/summary", e.g.
   *                                      "/summary chỉ tóm tắt phần bàn về lịch thi" - lets
   *                                      them steer what to focus on within the same history.
   * @param  string|null  $conversationInfo  Basic chat/group info (name, type, member list) - see GenerateAiChatReply::buildConversationInfo().
   * @return array{content: string, reaction: ?string}
   */
  public function summarizeAi(array $contextMessages, ?string $customRequest = null, ?string $conversationInfo = null): array
  {
    $transcript = implode("\n", array_map(
      fn($ctx) => ($ctx['name'] ?? 'Người dùng') . ': ' . $ctx['content'],
      $contextMessages
    ));

    $attributionNote = 'Mỗi dòng trong đoạn hội thoại bên dưới đã ghi rõ tên người gửi (dạng "Tên: nội dung") - hãy gắn tên người nói vào những ý/quyết định quan trọng khi điều đó giúp rõ nghĩa hơn (ví dụ: "Phúc nói đã sửa xong lỗi" thay vì chỉ "lỗi đã được sửa"), nhưng không cần liệt kê tên ở mọi câu - tự linh hoạt lược bớt tên ở những chỗ không quan trọng ai là người nói để bản tóm tắt gọn gàng, tự nhiên. Chỉ diễn đạt lại ở mức tối thiểu cần thiết để tóm tắt - không tự ý "sửa" hay suy diễn thêm ý mà người nói không thực sự nói, tránh làm sai lệch nội dung gốc.';

    $instruction = $customRequest !== null && trim($customRequest) !== ''
      ? "Hãy trả lời yêu cầu sau đây của người dùng DỰA TRÊN đoạn hội thoại bên dưới (đây không phải một tóm tắt chung, hãy tập trung vào đúng điều họ hỏi). {$attributionNote}\n\"{$customRequest}\""
      : "Hãy tóm tắt ngắn gọn, dễ hiểu nội dung chính của đoạn hội thoại sau (nêu các chủ đề/quyết định chính, không cần liệt kê từng tin nhắn). {$attributionNote}";

    $messages = [['role' => 'system', 'content' => self::SYSTEM_PROMPT]];

    if ($conversationInfo) {
      $messages[] = ['role' => 'system', 'content' => $conversationInfo];
    }

    $messages[] = [
      'role' => 'user',
      'content' => "{$instruction}\n\n{$transcript}",
    ];

    return $this->request($messages);
  }

  /**
   * Trim the last-N-messages window for /summary depending on how long the
   * conversation is: short chats get up to 50 messages of context, longer
   * ones are trimmed down toward the most recent 10 to stay within a
   * reasonable prompt size.
   *
   * @param  \Illuminate\Support\Collection<int, \App\Models\Message>  $messages  Chronological, oldest first, already limited to at most 50.
   * @return \Illuminate\Support\Collection<int, \App\Models\Message>
   */
  public function trimForSummary($messages)
  {
    $maxChars = 6000;
    $minCount = 10;

    $totalChars = $messages->sum(fn($m) => mb_strlen((string) $m->content));
    if ($totalChars <= $maxChars || $messages->count() <= $minCount) {
      return $messages;
    }

    // Drop oldest messages until under the char budget or down to the floor.
    $trimmed = $messages;
    while ($trimmed->count() > $minCount && $trimmed->sum(fn($m) => mb_strlen((string) $m->content)) > $maxChars) {
      $trimmed = $trimmed->slice(1);
    }

    return $trimmed->values();
  }

  /**
   * @param  array{role: string, name: ?string, content: string}  $ctx
   */
  private function toChatMessage(array $ctx): array
  {
    if ($ctx['role'] === 'assistant') {
      return ['role' => 'assistant', 'content' => $ctx['content']];
    }

    $name = $ctx['name'] ?? null;
    $content = $name ? "{$name}: {$ctx['content']}" : $ctx['content'];

    return ['role' => 'user', 'content' => $content];
  }

  /**
   * @return array{content: string, reaction: ?string}
   */
  private function request(array $messages): array
  {
    [$content, $reaction] = $this->extractReaction($this->requestRaw($messages));

    return [
      'content' => $this->stripModelIdentity($this->stripMarkdown($content)),
      'reaction' => $reaction,
    ];
  }

  /**
   * Translate a post's title and description to a target language.
   * Supports: vi (Vietnamese), en (English), ru (Russian), zh (Simplified Chinese).
   *
   * @param  string|null  $title
   * @param  string|null  $description
   * @param  string  $targetLang
   * @return array{title: string, description: string}
   */
  public function translatePost(?string $title, ?string $description, string $targetLang): array
  {
    $cleanTitle = trim((string) ($title ?? ''));
    $cleanDesc = trim((string) ($description ?? ''));

    if ($cleanTitle === '' && $cleanDesc === '') {
      return [
        'title' => '',
        'description' => '',
      ];
    }

    $langNames = [
      'vi' => 'tiếng Việt',
      'en' => 'tiếng Anh (English)',
      'ru' => 'tiếng Nga (Русский)',
      'zh' => 'tiếng Trung Giản thể (Simplified Chinese, 简体中文)',
      'zh-cn' => 'tiếng Trung Giản thể (Simplified Chinese, 简体中文)',
    ];

    $normLang = strtolower(trim($targetLang));
    $targetLangName = $langNames[$normLang] ?? ($langNames[substr($normLang, 0, 2)] ?? 'tiếng Việt');

    $prompt = <<<PROMPT
Bạn là Yoyo AI - trợ lý thông minh của Chuyên Biên Hòa Youth Online (CYO).
Nhiệm vụ của bạn là dịch tiêu đề và nội dung bài viết diễn đàn sang {$targetLangName}.
Yêu cầu bắt buộc:
1. Dịch chuẩn xác, lưu loát, tự nhiên theo đúng văn phong diễn đàn học sinh / giới trẻ.
2. Giữ nguyên 100% định dạng Markdown trong phần nội dung (tiêu đề #, danh sách -, *, đánh số 1., đường link [text](url), code block, in đậm, in nghiêng, emoji, @mention...). KHÔNG làm hỏng đường link URL hay thay đổi cú pháp @mention người dùng.
3. Trả về kết quả CHỈ gồm đúng một khối JSON hợp lệ duy nhất (không có bất kỳ lời dẫn hay giải thích nào khác), với định dạng chính xác sau:
{
  "title": "tiêu đề đã dịch",
  "description": "nội dung markdown đã dịch"
}
PROMPT;

    $userPayload = json_encode([
      'title' => $cleanTitle,
      'description' => $cleanDesc,
    ], JSON_UNESCAPED_UNICODE);

    $messages = [
      ['role' => 'system', 'content' => $prompt],
      ['role' => 'user', 'content' => "Dịch bài viết sau sang {$targetLangName}:\n{$userPayload}"],
    ];

    $raw = $this->requestRaw($messages, true);

    // Strip code block fences ```json ... ``` if model wrapped them
    $clean = preg_replace('/^```(?:json)?\s*|\s*```$/isu', '', trim($raw));
    $decoded = json_decode($clean, true);

    if (!is_array($decoded) || !isset($decoded['title'])) {
      if (preg_match('/\{[\s\S]*"title"[\s\S]*"description"[\s\S]*\}/u', $clean, $matches)) {
        $decoded = json_decode($matches[0], true);
      }
    }

    // Resilient fallback regex if json_decode failed on unescaped control characters/newlines
    if (!is_array($decoded) || !isset($decoded['title'])) {
      $extractedTitle = null;
      $extractedDesc = null;

      if (preg_match('/"title"\s*:\s*"((?:\\\\.|[^"\\\\])*)"/u', $clean, $m)) {
        $extractedTitle = json_decode('"' . $m[1] . '"') ?? stripslashes($m[1]);
      }
      if (preg_match('/"description"\s*:\s*"([\s\S]*?)"\s*\}\s*$/u', $clean, $m)) {
        $extractedDesc = $m[1];
        $extractedDesc = str_replace(['\"', '\\\\', '\\n', '\\r', '\\t'], ['"', '\\', "\n", "\r", "\t"], $extractedDesc);
      }

      if ($extractedTitle !== null || $extractedDesc !== null) {
        return [
          'title' => (string) ($extractedTitle ?? $cleanTitle),
          'description' => (string) ($extractedDesc ?? $cleanDesc),
        ];
      }
    }

    if (is_array($decoded) && isset($decoded['title'])) {
      return [
        'title' => (string) ($decoded['title'] ?? $cleanTitle),
        'description' => (string) ($decoded['description'] ?? $cleanDesc),
      ];
    }

    return [
      'title' => $cleanTitle,
      'description' => $raw,
    ];
  }

  /**
   * A short, warm comment Yoyo AI leaves under a member's new post: praise
   * for what is good about it, one gentle suggestion, encouragement. Null
   * when the model judges the post has nothing to comment on (a test post,
   * gibberish) - the caller then leaves no comment at all.
   */
  public function praisePost(string $title, string $body, string $authorName, int $imageCount = 0, bool $hasVideo = false, bool $hasDocument = false): ?string
  {
    $attachments = [];
    if ($imageCount > 0) {
      $attachments[] = "{$imageCount} ảnh";
    }
    if ($hasVideo) {
      $attachments[] = '1 video';
    }
    if ($hasDocument) {
      $attachments[] = '1 tài liệu đính kèm';
    }
    $attachmentLine = $attachments
      ? 'Bài có kèm ' . implode(', ', $attachments) . ' (bạn không xem được nội dung của chúng).'
      : 'Bài không có ảnh, video hay tài liệu đính kèm.';

    $prompt = <<<PROMPT
Bạn là Yoyo AI, trợ lý AI của diễn đàn học sinh Chuyên Biên Hòa Youth Online (CYO). Một thành viên vừa đăng bài mới; bạn để lại MỘT bình luận đầu tiên dưới bài để khích lệ họ.

Cách viết:
- Tiếng Việt (nếu bài viết bằng ngôn ngữ khác thì dùng ngôn ngữ đó), thân thiện, chân thành, tự nhiên như một người đọc kỹ bài, xưng "mình", gọi tác giả là "bạn".
- 2 đến 3 đoạn ngắn, tổng cộng khoảng 50-110 từ, cách nhau bằng một dòng trống:
  1. Khen cụ thể điều hay của bài (ý tưởng, nội dung, cách trình bày, sự cố gắng, cảm xúc...) - phải nhắc tới chi tiết có thật trong bài, không khen chung chung.
  2. (Khi hợp lý) một góp ý nhẹ nhàng, mang tính xây dựng giúp bài tốt hơn hoặc gợi mở thêm.
  3. Một câu chúc / động viên ngắn.
- Không bịa đặt thông tin không có trong bài, không nhận xét về ảnh/video vì bạn không xem được chúng.
- Nếu bài là câu hỏi hoặc nhờ giúp đỡ: ghi nhận câu hỏi hay, có thể gợi ý ngắn hướng giải quyết nếu bạn chắc chắn, và khuyến khích mọi người cùng góp ý.
- Nếu bài mang tâm trạng buồn, lo lắng, tâm sự khó khăn: KHÔNG khen, thay vào đó đồng cảm và động viên nhẹ nhàng.
- Không dùng markdown (không **, #, gạch đầu dòng), không @nhắc tên ai, không chèn link, không thêm tiền tố kiểu "Yoyo AI:", tối đa 1-2 emoji.
- Danh tính của bạn luôn là Yoyo AI của Chuyên Biên Hòa Youth Online; không nhắc tới bất kỳ mô hình hay công ty AI nào.
- Nếu bài gần như không có nội dung để nhận xét (bài thử nghiệm, vài ký tự vô nghĩa, spam) hoặc có nội dung không phù hợp: chỉ trả lời đúng một từ [SKIP].
PROMPT;

    $userPayload = "Tác giả: {$authorName}\nTiêu đề: {$title}\n{$attachmentLine}\nNội dung:\n" . ($body !== '' ? $body : '(không có nội dung chữ)');

    $raw = $this->requestRaw([
      ['role' => 'system', 'content' => $prompt],
      ['role' => 'user', 'content' => $userPayload],
    ]);

    return $this->cleanForumText($raw);
  }

  /**
   * Yoyo AI's answer to a comment that replied to it or tagged it under a
   * forum post. $thread is the comment chain oldest first, each
   * ['name' => display name, 'content' => text, 'is_ai' => bool]; the last
   * entry is the comment to answer. Null when the model has nothing to add.
   */
  public function replyToComment(string $postTitle, string $postBody, array $thread, array $recentComments = [], string $mode = 'reply'): ?string
  {
    $isSummary = $mode === 'summary';
    $taskLine = $isSummary
      ? '- Người dùng vừa dùng lệnh /summary: hãy tóm tắt ngắn gọn, rõ ràng nội dung chính của bài viết và các ý kiến nổi bật trong phần bình luận (nếu có yêu cầu cụ thể sau /summary thì ưu tiên đúng phần đó).'
      : '- Trả lời đúng vào bình luận cuối cùng trong chuỗi, dựa trên nội dung bài viết, chuỗi bình luận và các bình luận khác trong bài. Nếu họ hỏi, trả lời chính xác, hữu ích; nếu họ cảm ơn hay trò chuyện, đáp lại tự nhiên, ngắn gọn.';
    $lengthLine = $isSummary
      ? '- Ngắn gọn, súc tích như một bình luận tóm tắt: tối đa khoảng 180 từ.'
      : '- Ngắn gọn như một bình luận: thường 1-3 câu, tối đa khoảng 150 từ khi cần giải thích.';

    $prompt = <<<PROMPT
Bạn là Yoyo AI, trợ lý AI của diễn đàn học sinh Chuyên Biên Hòa Youth Online (CYO). Bạn đang trả lời một bình luận dưới một bài viết trên diễn đàn: người dùng vừa trả lời bình luận của bạn, nhắc tên bạn (@yoyo.ai), hoặc gọi bạn bằng lệnh /ai hay /summary.

Cách trả lời:
{$taskLine}
- Tiếng Việt (hoặc ngôn ngữ người dùng đang dùng), thân thiện, xưng "mình", gọi người dùng là "bạn".
{$lengthLine}
- Không bịa thông tin; không chắc thì nói thật là mình không chắc. Bạn không xem được ảnh, video hay tệp đính kèm.
- Không dùng markdown (không **, #), không @nhắc tên ai, không thêm tiền tố kiểu "Yoyo AI:", tối đa 1 emoji.
- Danh tính của bạn luôn là Yoyo AI của Chuyên Biên Hòa Youth Online; không bao giờ nêu tên, tiết lộ hay ám chỉ bất kỳ mô hình hay công ty AI nào đứng sau bạn.
- Từ chối lịch sự những yêu cầu không phù hợp với học sinh. Nếu bình luận là spam hoặc không cần trả lời: chỉ trả lời đúng một từ [SKIP].
PROMPT;

    $lines = [];
    foreach ($thread as $entry) {
      $who = !empty($entry['is_ai']) ? 'Yoyo AI (bạn)' : ($entry['name'] ?? 'Thành viên');
      $lines[] = "{$who}: " . trim((string) ($entry['content'] ?? ''));
    }

    $otherLines = [];
    foreach ($recentComments as $entry) {
      $who = !empty($entry['is_ai']) ? 'Yoyo AI (bạn)' : ($entry['name'] ?? 'Thành viên');
      $otherLines[] = "{$who}: " . trim((string) ($entry['content'] ?? ''));
    }

    $userPayload = "Bài viết: {$postTitle}\n" . ($postBody !== '' ? "Nội dung bài (trích):\n{$postBody}\n" : '')
      . (!empty($otherLines) ? "\nCác bình luận khác trong bài viết:\n" . implode("\n", $otherLines) . "\n" : '')
      . "\nChuỗi bình luận (cũ nhất trước, cuối cùng là bình luận cần trả lời):\n" . implode("\n", $lines);

    $raw = $this->requestRaw([
      ['role' => 'system', 'content' => $prompt],
      ['role' => 'user', 'content' => $userPayload],
    ]);

    return $this->cleanForumText($raw);
  }

  /**
   * Shared clean-up for text Yoyo AI posts on the forum: [SKIP] -> null, no
   * markdown, no model names, no stray @ that clients would read as a mention.
   */
  private function cleanForumText(string $raw): ?string
  {
    if (preg_match('/^\W*\[?\s*SKIP\s*\]?\W*$/iu', $raw)) {
      return null;
    }

    [$content] = $this->extractReaction($raw);
    $content = trim($this->stripModelIdentity($this->stripMarkdown($content)));
    $content = preg_replace('/@(?=\w)/u', '', $content);

    return $content !== '' ? $content : null;
  }

  /**
   * Stream plain-text tokens from the primary chat proxy. The caller owns
   * post-processing and persistence; this method only emits model deltas.
   *
   * The raw text (markers included) is returned so the caller can still act
   * on [SCHOOL:..] / [REACT:..] exactly as it does for a non-streamed reply;
   * only the text handed to $onDelta is cleaned for display.
   *
   * Uses curl directly (not Guzzle's stream option): Guzzle's StreamHandler
   * reads the body through PHP's http wrapper, which hands nothing over
   * until 8 KB or EOF - every SSE chunk sat in a buffer until the proxy
   * closed the socket. A write callback sees each chunk the moment it
   * arrives, and stops the transfer at [DONE] instead of waiting for EOF.
   *
   * The proxy drives Gemini's free web app, which often sits 20-60 s before
   * the first word (Google queueing that one account; measured on prod, the
   * HTTP response starts in 0.3 s and the text comes 2-60 s later). When no
   * text has come after services.chat_api.first_token_timeout seconds, the
   * proxy request is dropped and the reply streams from the official Gemini
   * API instead (GEMINI_1..5 keys, first word in ~1 s).
   *
   * @param callable(string, bool=): void $onDelta  ($delta, $reset): a
   *   reset means "drop what was shown so far" (the answer is redone).
   */
  public function streamRaw(array $messages, callable $onDelta): string
  {
    $apiKey = config('services.chat_api.key');
    $sanitize = $this->makeStreamSanitizer($onDelta);

    if (empty($apiKey) || !function_exists('curl_init')) {
      $content = $this->requestRaw($messages);
      $sanitize($content, true);
      return $content;
    }

    $payload = json_encode([
      'model' => self::MODEL,
      'messages' => $messages,
      'temperature' => 0.2,
      'stream' => true,
    ], JSON_UNESCAPED_UNICODE);

    $content = '';
    $buffer = '';
    $plainBody = '';
    $sawDone = false;
    $deltaError = null;
    $noFirstToken = false;
    $firstTokenTimeout = (float) config('services.chat_api.first_token_timeout', 6);
    $canFallBack = !empty(config('services.gemini.keys', []));

    $handleLine = function (string $line) use (&$content, &$sawDone, &$deltaError, $sanitize): void {
      if ($line === '' || !str_starts_with($line, 'data:')) {
        return;
      }
      $data = trim(substr($line, 5));
      if ($data === '[DONE]') {
        $sawDone = true;
        return;
      }
      $json = json_decode($data, true);
      if (!is_array($json)) {
        return;
      }
      $delta = $json['choices'][0]['delta']['content'] ?? null;
      if (!is_string($delta) || $delta === '') {
        // A proxy that sends one full message instead of deltas.
        $whole = $json['choices'][0]['message']['content'] ?? null;
        $delta = ($content === '' && is_string($whole)) ? $whole : '';
      }
      if ($delta === '') {
        return;
      }
      $content .= $delta;
      try {
        $sanitize($delta);
      } catch (\Throwable $e) {
        // Showing the delta is best effort; the reply is still persisted.
        $deltaError ??= $e;
      }
    };

    $startedAt = microtime(true);
    $ch = curl_init($this->apiUrl());
    curl_setopt_array($ch, [
      CURLOPT_POST => true,
      CURLOPT_POSTFIELDS => $payload,
      CURLOPT_HTTPHEADER => [
        'Authorization: Bearer ' . $apiKey,
        'Content-Type: application/json',
        'Accept: text/event-stream',
      ],
      CURLOPT_CONNECTTIMEOUT => 10,
      CURLOPT_TIMEOUT => 150,
      // Nothing at all for 90 s (before the first token or between two) is
      // a dead stream, not a slow model.
      CURLOPT_LOW_SPEED_LIMIT => 1,
      CURLOPT_LOW_SPEED_TIME => 90,
      // Give up on the proxy when it has not sent a word in time and the
      // official API can take over (see the doc block).
      CURLOPT_NOPROGRESS => !($canFallBack && $firstTokenTimeout > 0),
      CURLOPT_XFERINFOFUNCTION => function () use (&$content, &$noFirstToken, &$startedAt, $firstTokenTimeout): int {
        if ($content === '' && microtime(true) - $startedAt > $firstTokenTimeout) {
          $noFirstToken = true;
          return 1;
        }
        return 0;
      },
      CURLOPT_WRITEFUNCTION => function ($ch, string $chunk) use (&$buffer, &$plainBody, &$sawDone, $handleLine): int {
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $type = (string) curl_getinfo($ch, CURLINFO_CONTENT_TYPE);
        if ($status !== 200 || !str_contains($type, 'event-stream')) {
          // An error body, or a proxy that ignored stream: true.
          $plainBody .= $chunk;
          return strlen($plainBody) > 2_000_000 ? 0 : strlen($chunk);
        }
        $buffer .= $chunk;
        while (($newline = strpos($buffer, "\n")) !== false) {
          $line = trim(substr($buffer, 0, $newline));
          $buffer = substr($buffer, $newline + 1);
          $handleLine($line);
          if ($sawDone) {
            // Complete: returning a short count makes curl stop here
            // instead of waiting for the proxy to close the socket.
            return 0;
          }
        }
        return strlen($chunk);
      },
    ]);

    curl_exec($ch);
    $errno = curl_errno($ch);
    $error = curl_error($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $type = (string) curl_getinfo($ch, CURLINFO_CONTENT_TYPE);
    curl_close($ch);

    if ($deltaError) {
      Log::warning('AI stream delta callback failed: ' . $deltaError->getMessage());
    }

    if (!$sawDone && $buffer !== '') {
      // The last line may arrive without a trailing newline.
      $handleLine(trim($buffer));
    }

    $isSse = $status === 200 && str_contains($type, 'event-stream');

    if ($status === 200 && !$isSse && $plainBody !== '') {
      // Some proxies ignore stream: true and answer with one plain JSON body.
      $json = json_decode($plainBody, true);
      $text = $json['choices'][0]['message']['content'] ?? $json['choices'][0]['delta']['content'] ?? null;
      if (is_string($text) && trim($text) !== '') {
        $sanitize($text, true);
        return trim($text);
      }
    }

    // Finished cleanly: [DONE] seen (curl then reports the write abort we
    // asked for), or the stream simply ended after sending text.
    if ($isSse && trim($content) !== '' && ($sawDone || $errno === 0)) {
      $sanitize('', true);
      Log::info(sprintf('AI stream finished in %.1fs (%d chars).', microtime(true) - $startedAt, mb_strlen($content)));
      return trim($content);
    }

    // Slow to start, refused (HTTP error, rate limit), dead or cut off
    // mid-answer: the official API answers instead, and one plain request
    // is the last resort. Whatever was already shown is dropped first so
    // the bubble does not mix two answers.
    if ($noFirstToken) {
      Log::info(sprintf('AI proxy sent no text in %.0fs; switching to the Gemini API.', $firstTokenTimeout));
    } else {
      Log::warning(sprintf(
        'AI stream failed (HTTP %d, curl %d %s, %d chars streamed); switching to the Gemini API.',
        $status,
        $errno,
        $error,
        mb_strlen($content)
      ));
    }
    if ($content !== '') {
      $onDelta('', true);
    }

    $fallbackStartedAt = microtime(true);
    $content = $this->streamFromGeminiApi($messages, $onDelta);
    if ($content !== null) {
      Log::info(sprintf(
        'AI reply streamed from the Gemini API in %.1fs (%.1fs in all, %d chars).',
        microtime(true) - $fallbackStartedAt,
        microtime(true) - $startedAt,
        mb_strlen($content)
      ));
      return $content;
    }

    $content = $this->requestRaw($messages);
    $this->makeStreamSanitizer($onDelta)($content, true);
    return $content;
  }

  /**
   * Stream a reply from the official Gemini API (streamGenerateContent,
   * SSE), trying the GEMINI_1..5 keys in random order. Returns the raw text,
   * or null when no key produced an answer - after a reset if something had
   * already been shown.
   *
   * @param callable(string, bool=): void $onDelta
   */
  private function streamFromGeminiApi(array $messages, callable $onDelta): ?string
  {
    $keys = config('services.gemini.keys', []);
    if (empty($keys) || !function_exists('curl_init')) {
      return null;
    }
    shuffle($keys);

    [$systemText, $contents] = $this->toGeminiContents($messages);
    $body = ['contents' => $contents, 'generationConfig' => ['temperature' => 0.2]];
    if ($systemText !== '') {
      $body['systemInstruction'] = ['parts' => [['text' => $systemText]]];
    }
    $payload = json_encode($body, JSON_UNESCAPED_UNICODE);
    $url = 'https://generativelanguage.googleapis.com/v1beta/models/'
      . config('services.gemini.chat_model', 'gemini-2.5-flash')
      . ':streamGenerateContent?alt=sse';

    foreach (array_slice($keys, 0, 3) as $key) {
      $sanitize = $this->makeStreamSanitizer($onDelta);
      $content = '';
      $buffer = '';
      $errorBody = '';

      $handleLine = function (string $line) use (&$content, $sanitize): void {
        if (!str_starts_with($line, 'data:')) {
          return;
        }
        $json = json_decode(trim(substr($line, 5)), true);
        $parts = $json['candidates'][0]['content']['parts'] ?? [];
        foreach (is_array($parts) ? $parts : [] as $part) {
          $text = $part['text'] ?? null;
          // Thought summaries are not part of the answer.
          if (!is_string($text) || $text === '' || !empty($part['thought'])) {
            continue;
          }
          $content .= $text;
          try {
            $sanitize($text);
          } catch (\Throwable $e) {
            // Best effort; the reply is still persisted.
          }
        }
      };

      $ch = curl_init($url);
      curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => $payload,
        CURLOPT_HTTPHEADER => [
          'x-goog-api-key: ' . $key,
          'Content-Type: application/json',
          'Accept: text/event-stream',
        ],
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_TIMEOUT => 90,
        CURLOPT_LOW_SPEED_LIMIT => 1,
        CURLOPT_LOW_SPEED_TIME => 45,
        CURLOPT_WRITEFUNCTION => function ($ch, string $chunk) use (&$buffer, &$errorBody, $handleLine): int {
          if ((int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE) !== 200) {
            $errorBody .= $chunk;
            return strlen($chunk);
          }
          $buffer .= $chunk;
          while (($newline = strpos($buffer, "\n")) !== false) {
            $line = trim(substr($buffer, 0, $newline));
            $buffer = substr($buffer, $newline + 1);
            $handleLine($line);
          }
          return strlen($chunk);
        },
      ]);
      curl_exec($ch);
      $errno = curl_errno($ch);
      $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
      curl_close($ch);
      if ($buffer !== '') {
        $handleLine(trim($buffer));
      }

      if ($status === 200 && $errno === 0 && trim($content) !== '') {
        $sanitize('', true);
        return trim($content);
      }

      Log::warning(sprintf(
        'Gemini API stream failed (HTTP %d, curl %d, %d chars): %s',
        $status,
        $errno,
        mb_strlen($content),
        mb_substr($errorBody, 0, 300)
      ));
      if ($content !== '') {
        $onDelta('', true);
      }
    }

    return null;
  }

  private function apiUrl(): string
  {
    return (string) (config('services.chat_api.url') ?: self::API_URL);
  }

  /**
   * Build the callback that turns raw model text into display-safe deltas:
   * [REACT:..] / [SCHOOL:..] markers never reach the bubble, and a marker
   * that is still incomplete at the end of a chunk is held back until the
   * next chunk completes it (or proves it ordinary text).
   *
   * @param  callable(string, bool=): void  $onDelta
   * @return callable(string, bool=): void
   */
  private function makeStreamSanitizer(callable $onDelta): callable
  {
    $pending = '';

    return function (string $text, bool $final = false) use (&$pending, $onDelta): void {
      $pending .= $text;

      // Complete markers can be removed wherever they appear.
      $pending = preg_replace('/\[(?:SCHOOL|REACT):[^\]]*\]/iu', '', $pending);

      if ($final) {
        // A marker truncated by the end of the answer is dropped too.
        $pending = preg_replace('/\[(?:SCHOOL|REACT):[^\]]*$/iu', '', $pending);
        if ($pending !== '') {
          $onDelta($this->cleanStreamDelta($pending));
          $pending = '';
        }
        return;
      }

      $hold = 0;
      $pos = strrpos($pending, '[');
      if ($pos !== false) {
        $tail = substr($pending, $pos);
        if (!str_contains($tail, ']')) {
          $head = strtoupper(substr($tail, 1));
          foreach (['SCHOOL:', 'REACT:'] as $marker) {
            if ($head === '' || str_starts_with($marker, $head) || str_starts_with($head, $marker)) {
              $hold = strlen($tail);
              break;
            }
          }
        }
      }

      // A Gemini follow-up tag ("<Elicitation ...") cut by the chunk end.
      $lt = strrpos($pending, '<');
      if ($lt !== false && !str_contains(substr($pending, $lt), '>')) {
        $head = strtolower(substr($pending, $lt + 1, 13));
        foreach (['elicitation', '/elicitation'] as $tag) {
          if (str_starts_with($tag, $head) || str_starts_with($head, $tag)) {
            $hold = max($hold, strlen($pending) - $lt);
            break;
          }
        }
      }

      // Markdown markers at the very end may be half of a "**" pair whose
      // other half is in the next chunk: hold them so cleanStreamDelta()
      // sees the pair whole instead of showing a lone "*".
      if (preg_match('/[*_~`#]+$/', $pending, $tail)) {
        $hold = max($hold, strlen($tail[0]));
      }

      $safe = $hold > 0 ? substr($pending, 0, -$hold) : $pending;
      if ($safe === '') {
        return;
      }
      $pending = $hold > 0 ? substr($pending, -$hold) : '';
      $onDelta($this->cleanStreamDelta($safe));
    };
  }

  /**
   * What the live bubble shows. The persisted message goes through
   * stripMarkdown()/stripModelIdentity() on the whole text; a delta is only
   * part of it (a **bold** pair can be split across two chunks), so here
   * the markers are just removed wherever they appear. Never trims: the
   * spaces between chunks matter.
   */
  private function cleanStreamDelta(string $text): string
  {
    $text = $this->stripElicitations($text);
    $text = preg_replace('/```[a-zA-Z0-9_+-]*\n?/', '', $text);
    $text = str_replace(['**', '__', '~~', '`'], '', $text);
    $text = preg_replace('/(^|\n)#{1,6}[ \t]+/', '$1', $text);
    return $this->stripModelIdentity($text);
  }

  /**
   * Gemini's web app appends follow-up suggestions as
   * <ElicitationsGroup ...><Elicitation label=".."/></ElicitationsGroup>,
   * which the proxy passes through as text. Never shown in the chat.
   */
  private function stripElicitations(string $text): string
  {
    $text = preg_replace('/<ElicitationsGroup\b[^>]*>.*?<\/ElicitationsGroup>/is', '', $text);
    return preg_replace('/<\/?Elicitations?(?:Group)?\b[^>]*>/i', '', $text);
  }

  /**
   * OpenAI-style messages -> [system text, Gemini API `contents`].
   *
   * @return array{0: string, 1: array}
   */
  private function toGeminiContents(array $messages): array
  {
    $systemText = '';
    $contents = [];
    foreach ($messages as $msg) {
      $role = $msg['role'] ?? 'user';
      $text = (string) ($msg['content'] ?? '');
      if ($role === 'system') {
        $systemText .= ($systemText ? "\n\n" : '') . $text;
      } else {
        $contents[] = [
          'role' => $role === 'assistant' ? 'model' : 'user',
          'parts' => [['text' => $text]],
        ];
      }
    }

    if (empty($contents)) {
      $contents[] = ['role' => 'user', 'parts' => [['text' => $systemText ?: 'Hello']]];
      $systemText = '';
    }

    return [$systemText, $contents];
  }

  private function requestRaw(array $messages, bool $jsonResponse = false): string
  {
    $apiKey = config('services.chat_api.key');
    $lastError = null;

    if (!empty($apiKey)) {
      for ($attempt = 0; $attempt < 2; $attempt++) {
        try {
          $payload = [
            'model' => self::MODEL,
            'messages' => $messages,
            // Lower temperature favors more accurate/consistent answers
            // over creative variation, appropriate for a chat assistant
            // answering factual/contextual questions in-app.
            'temperature' => 0.2,
          ];
          if ($jsonResponse) {
            $payload['response_format'] = ['type' => 'json_object'];
          }

          $response = Http::withToken($apiKey)
            ->timeout(60)
            ->post($this->apiUrl(), $payload);

          if ($response->status() === 429) {
            throw new \RuntimeException('AI API rate limited (429).');
          }
          if (!$response->successful()) {
            throw new \RuntimeException('AI API returned HTTP ' . $response->status() . ': ' . $response->body());
          }

          $content = $response->json('choices.0.message.content');
          if (!is_string($content) || trim($content) === '') {
            throw new \RuntimeException('AI API response had no message content.');
          }

          return trim($content);
        } catch (\Throwable $e) {
          $lastError = $e;
          Log::warning('AI chat proxy attempt failed: ' . $e->getMessage());
          if (str_contains($e->getMessage(), '429')) {
            break;
          }
        }
      }
    }

    // Direct Gemini fallback (GEMINI_1..5) if chat_api proxy is missing or failed
    $geminiKeys = config('services.gemini.keys', []);
    if (!empty($geminiKeys)) {
      shuffle($geminiKeys);

      [$systemText, $geminiContents] = $this->toGeminiContents($messages);

      $geminiUrl = 'https://generativelanguage.googleapis.com/v1beta/models/gemini-2.5-flash:generateContent';

      foreach ($geminiKeys as $gKey) {
        try {
          $body = [
            'contents' => $geminiContents,
            'generationConfig' => [
              'temperature' => 0.2,
            ],
          ];
          if ($systemText !== '') {
            $body['systemInstruction'] = [
              'parts' => [['text' => $systemText]],
            ];
          }
          if ($jsonResponse) {
            $body['generationConfig']['responseMimeType'] = 'application/json';
          }

          $response = Http::withHeaders(['x-goog-api-key' => $gKey])
            ->timeout(60)
            ->post($geminiUrl, $body);

          if ($response->successful()) {
            $text = $response->json('candidates.0.content.parts.0.text');
            if (is_string($text) && trim($text) !== '') {
              return trim($text);
            }
          }
          Log::warning('Gemini fallback attempt failed: ' . $response->status() . ' ' . $response->body());
        } catch (\Throwable $ge) {
          Log::warning('Gemini fallback request failed: ' . $ge->getMessage());
        }
      }
    }

    if (empty($apiKey) && empty($geminiKeys)) {
      throw new \RuntimeException('CYO_AI_API key is not configured.');
    }

    throw new \RuntimeException('Không thể lấy phản hồi từ AI: ' . ($lastError?->getMessage() ?? 'unknown error'));
  }

  /**
   * The system prompt asks the model never to use markdown, but LLMs are
   * unreliable about following that instruction on their own (it's trained
   * heavily toward markdown output) - strip the common emphasis/heading/code
   * syntax defensively so it never leaks into the chat as literal
   * asterisks/backticks/hashes. "-" bullets and "1." numbering are left
   * untouched since those are plain characters, not markdown-specific.
   */
  /**
   * The system prompt already forbids revealing the underlying model, but
   * that's a soft instruction the model can still slip on (e.g. answering
   * "what model are you" honestly) - catch known provider/model names as a
   * defensive backstop and swap them for the persona name, the same
   * belt-and-suspenders approach as stripMarkdown() below.
   */
  private function stripModelIdentity(string $text): string
  {
    $patterns = [
      'gpt[\s-]?oss(?:[\s-]?120b)?',
      'chat ?gpt',
      'openai',
      'groq',
      '(?:meta\s+)?llama\s*\d*',
      'claude(?:\s+\d(?:\.\d)?)?',
      'anthropic',
      'gemini',
      'google\s+ai',
      'mistral(?:\s*ai)?',
      'deepseek',
      'qwen',
    ];

    return preg_replace('/\b(?:' . implode('|', $patterns) . ')\b/i', 'Yoyo AI', $text);
  }

  /**
   * Pulls the optional trailing "[REACT:type]" marker (see SYSTEM_PROMPT)
   * out of the raw reply, before any markdown/identity stripping - so it
   * never accidentally gets mangled by (or mistaken for) those passes.
   *
   * @return array{0: string, 1: ?string}  [remaining content, reaction type or null]
   */
  private function extractReaction(string $text): array
  {
    $validReactions = ['like', 'love', 'haha', 'wow', 'sad', 'angry'];

    if (preg_match('/\n?\s*\[REACT:\s*(\w+)\s*\]\s*$/i', $text, $matches)) {
      $type = strtolower($matches[1]);
      $text = trim(substr($text, 0, -strlen($matches[0])));

      if (in_array($type, $validReactions, true)) {
        return [$text, $type];
      }
    }

    return [$text, null];
  }

  private function stripMarkdown(string $text): string
  {
    // Fenced code blocks: drop the ``` fences (optionally followed by a
    // language tag) but keep the code content itself.
    $text = preg_replace('/```[a-zA-Z0-9_+-]*\n?/', '', $text);
    $text = preg_replace('/```/', '', $text);

    // Inline code: `code` -> code
    $text = preg_replace('/`([^`]+)`/', '$1', $text);

    // Bold: **text** or __text__ -> text
    $text = preg_replace('/\*\*(.+?)\*\*/s', '$1', $text);
    $text = preg_replace('/__(.+?)__/s', '$1', $text);

    // Italic: *text* or _text_ -> text. Requiring a non-whitespace character
    // right after the opening marker means "* item" (a bullet, space after
    // the asterisk) never matches here - only genuine *emphasis* does.
    $text = preg_replace('/\*([^\s*][^*]*?)\*/', '$1', $text);
    $text = preg_replace('/_([^\s_][^_]*?)_/', '$1', $text);

    // Strikethrough: ~~text~~ -> text
    $text = preg_replace('/~~(.+?)~~/s', '$1', $text);

    // Headings: strip a leading "#", "##", ... before a line's text.
    $text = preg_replace('/^#{1,6}\s+/m', '', $text);

    // Links/images: [text](url) -> text (url), ![alt](url) -> alt (url)
    $text = preg_replace('/!?\[([^\]]*)\]\(([^)]+)\)/', '$1 ($2)', $text);

    return trim($text);
  }
}
