#include <ZXing/ReadBarcode.h>
#include <ZXing/ReaderOptions.h>
#include <ZXing/Version.h>

#include <algorithm>
#include <cstdint>
#include <iostream>
#include <limits>
#include <string>
#include <vector>

namespace {
constexpr std::size_t max_input_bytes = 12'001'000;
constexpr std::uint64_t max_pixels = 4'000'000;

bool read_token(const std::vector<std::uint8_t>& input, std::size_t& offset, std::string& token)
{
    token.clear();
    while (offset < input.size() && (input[offset] == ' ' || input[offset] == '\n' || input[offset] == '\r' || input[offset] == '\t'))
        ++offset;
    while (offset < input.size() && input[offset] != ' ' && input[offset] != '\n' && input[offset] != '\r' && input[offset] != '\t') {
        if (token.size() >= 16)
            return false;
        token.push_back(static_cast<char>(input[offset++]));
    }
    return !token.empty();
}

bool parse_positive(const std::string& token, int& value)
{
    if (token.empty() || token.size() > 8)
        return false;
    std::uint64_t parsed = 0;
    for (const unsigned char character : token) {
        if (character < '0' || character > '9')
            return false;
        parsed = parsed * 10 + (character - '0');
        if (parsed > static_cast<std::uint64_t>(std::numeric_limits<int>::max()))
            return false;
    }
    value = static_cast<int>(parsed);
    return value > 0;
}

void print_error(const char* code)
{
    std::cout << "{\"protocol_version\":1,\"decoder_version\":\"3.2.2\",\"status\":\"error\",\"error_code\":\"" << code << "\",\"symbol_count\":0}\n";
}

void print_hex(const std::vector<std::uint8_t>& bytes)
{
    constexpr char digits[] = "0123456789abcdef";
    for (const std::uint8_t byte : bytes) {
        std::cout.put(digits[byte >> 4]);
        std::cout.put(digits[byte & 0x0f]);
    }
}
}

int main()
{
    std::vector<std::uint8_t> input;
    input.reserve(1024);
    char buffer[8192];
    while (std::cin.good()) {
        std::cin.read(buffer, sizeof(buffer));
        const auto count = static_cast<std::size_t>(std::cin.gcount());
        if (input.size() + count > max_input_bytes) {
            print_error("input_too_large");
            return 0;
        }
        input.insert(input.end(), buffer, buffer + count);
    }

    std::size_t offset = 0;
    std::string magic, widthToken, heightToken, maxValueToken;
    int width = 0, height = 0, maxValue = 0;
    if (!read_token(input, offset, magic) || magic != "P6"
        || !read_token(input, offset, widthToken) || !parse_positive(widthToken, width)
        || !read_token(input, offset, heightToken) || !parse_positive(heightToken, height)
        || !read_token(input, offset, maxValueToken) || !parse_positive(maxValueToken, maxValue)
        || maxValue != 255 || offset >= input.size()
        || (input[offset] != ' ' && input[offset] != '\n' && input[offset] != '\r' && input[offset] != '\t')) {
        print_error("invalid_raster");
        return 0;
    }
    ++offset;
    const auto pixels = static_cast<std::uint64_t>(width) * static_cast<std::uint64_t>(height);
    if (pixels == 0 || pixels > max_pixels || pixels > (max_input_bytes / 3)
        || input.size() - offset != pixels * 3) {
        print_error("invalid_raster");
        return 0;
    }

    try {
        const auto* rgb = input.data() + offset;
        const ZXing::ImageView image(rgb, width, height, ZXing::ImageFormat::RGB);
        ZXing::ReaderOptions options;
        options.formats(ZXing::BarcodeFormat::QRCode).tryHarder(true).tryRotate(true).maxNumberOfSymbols(2);
        const auto results = ZXing::ReadBarcodes(image, options);
        const auto count = std::min<std::size_t>(results.size(), 2);
        if (count == 0) {
            std::cout << "{\"protocol_version\":1,\"decoder_version\":\"3.2.2\",\"status\":\"no_symbol\",\"symbol_count\":0}\n";
            return 0;
        }
        if (count > 1) {
            std::cout << "{\"protocol_version\":1,\"decoder_version\":\"3.2.2\",\"status\":\"multiple_symbols\",\"symbol_count\":2,\"count_is_lower_bound\":true}\n";
            return 0;
        }

        const auto& bytes = results.front().bytes();
        if (bytes.empty() || bytes.size() > 2953) {
            print_error("payload_size_unsupported");
            return 0;
        }
        std::cout << "{\"protocol_version\":1,\"decoder_version\":\"3.2.2\",\"status\":\"decoded\",\"symbol_count\":1,\"payload_byte_length\":" << bytes.size() << ",\"payload_hex\":\"";
        print_hex(bytes);
        std::cout << "\"}\n";
    } catch (...) {
        print_error("decoder_failure");
    }
    return 0;
}
