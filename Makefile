CXX      = g++
CXXFLAGS = -std=c++17 -O2 -Wall -Wextra -fstack-protector-strong -D_FORTIFY_SOURCE=2 -fPIE
LDFLAGS  = -lssl -lcrypto -lpthread -lyaml-cpp -pie -Wl,-z,relro,-z,now -Wl,-z,noexecstack
SRC      = src/main.cpp
TARGET   = build/mcaster1-stacksmith

all: $(TARGET)

$(TARGET): $(SRC)
	@mkdir -p build
	$(CXX) $(CXXFLAGS) -o $@ $< $(LDFLAGS)
	@echo "Built: $@"

clean:
	rm -f $(TARGET)

.PHONY: all clean
