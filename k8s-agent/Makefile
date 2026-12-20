BINARY    := stacksmith-k8s-agent
MODULE    := github.com/mcaster1/stacksmith-k8s-agent
VERSION   := $(shell date +%Y%m%d-%H%M%S)
GOFLAGS   := -trimpath -ldflags="-s -w -X main.buildVersion=$(VERSION)"
BUILD_DIR := build

.PHONY: all linux clean fmt vet

all: linux

linux:
	@mkdir -p $(BUILD_DIR)/linux
	GOOS=linux GOARCH=amd64 go build $(GOFLAGS) -o $(BUILD_DIR)/linux/$(BINARY) .
	@echo "Built: $(BUILD_DIR)/linux/$(BINARY)"

fmt:
	gofmt -w .

vet:
	go vet ./...

clean:
	rm -rf $(BUILD_DIR)
