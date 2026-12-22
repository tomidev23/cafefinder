#include <algorithm>
#include <chrono>
#include <cstdint>
#include <cstdlib>
#include <iostream>
#include <limits>
#include <string>
#include <thread>
#include <vector>
#include <sys/resource.h>

namespace {
constexpr const char* valid_result = "{\"protocol_version\":1,\"decoder_version\":\"3.2.2\",\"status\":\"decoded\",\"symbol_count\":1,\"payload_byte_length\":1,\"payload_hex\":\"61\"}\n";

int mode_from_input()
{
    std::string input;
    char buffer[4096];
    while (std::cin.read(buffer, sizeof(buffer)) || std::cin.gcount() > 0) {
        input.append(buffer, static_cast<std::size_t>(std::cin.gcount()));
    }

    const auto header_end = input.find("255\n");
    if (header_end == std::string::npos || input.size() <= header_end + 4)
        return -1;

    return static_cast<unsigned char>(input[header_end + 4]);
}
}

int main()
{
    const int mode = mode_from_input();
    if (mode == 0) {
        rlimit descriptors{};
        rlimit addressSpace{};
        if (getrlimit(RLIMIT_NOFILE, &descriptors) != 0 || descriptors.rlim_cur > 16
            || getrlimit(RLIMIT_AS, &addressSpace) != 0 || addressSpace.rlim_cur > 268'435'456
            || std::getenv("CAFEFINDER_SYNTHETIC_SECRET") != nullptr)
            return 31;
        std::cout << valid_result;
        return 0;
    }
    if (mode == 1) return 23;
    if (mode == 2) {
        std::cout << "{\"protocol_version\":2,\"decoder_version\":\"3.2.2\",\"status\":\"decoded\",\"symbol_count\":1,\"payload_byte_length\":1,\"payload_hex\":\"61\"}\n";
        return 0;
    }
    if (mode == 3) {
        std::cout << "not-json\n";
        return 0;
    }
    if (mode == 4) {
        std::cout << "{\"protocol_version\":1,\"decoder_version\":\"3.2.2\",\"status\":\"decoded\",\"symbol_count\":1,\"payload_byte_length\":2,\"payload_hex\":\"61\"}\n";
        return 0;
    }
    if (mode == 5) {
        std::cout << std::string(20'000, 'x');
        return 0;
    }
    if (mode == 6) {
        std::cerr << std::string(5'000, 'e');
        return 0;
    }
    if (mode == 7) {
        std::this_thread::sleep_for(std::chrono::seconds(2));
        std::cout << valid_result;
        return 0;
    }
    if (mode == 8) {
        volatile std::uint64_t value = 0;
        while (true) {
            value += 1;
            if (value == std::numeric_limits<std::uint64_t>::max())
                std::cout.put('x');
        }
    }
    if (mode == 9) {
        std::vector<std::uint8_t> memory(512U * 1024U * 1024U);
        for (std::size_t index = 0; index < memory.size(); index += 4096)
            memory[index] = 1;
        std::cout << valid_result;
        return 0;
    }

    return 32;
}
