BINARY    := stacksmith-agent-public
MODULE    := github.com/mcaster1/stacksmith-agent-public
VERSION   := $(shell date +%Y%m%d-%H%M%S)
GOFLAGS   := -trimpath -ldflags="-s -w -X main.buildVersion=$(VERSION)"
BUILD_DIR := build

.PHONY: all linux windows clean fmt vet

all: linux windows

linux:
	@mkdir -p $(BUILD_DIR)/linux
	GOOS=linux GOARCH=amd64 go build $(GOFLAGS) -o $(BUILD_DIR)/linux/$(BINARY) .
	@echo "Built: $(BUILD_DIR)/linux/$(BINARY)"

windows:
	@mkdir -p $(BUILD_DIR)/windows
	GOOS=windows GOARCH=amd64 go build $(GOFLAGS) -o $(BUILD_DIR)/windows/$(BINARY).exe .
	@echo "Built: $(BUILD_DIR)/windows/$(BINARY).exe"

fmt:
	gofmt -w .

vet:
	go vet ./...

clean:
	rm -rf $(BUILD_DIR)
