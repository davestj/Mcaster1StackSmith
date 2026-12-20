BUILD_VERSION := $(shell date +%Y%m%d-%H%M%S)

.PHONY: build linux windows darwin install

build: darwin

darwin:
	go build -trimpath -ldflags="-s -w" -o build/mc1ctl .
	@echo "Built: build/mc1ctl"

linux:
	GOOS=linux GOARCH=amd64 go build -trimpath -ldflags="-s -w" -o build/linux/mc1ctl .
	@echo "Built: build/linux/mc1ctl"

windows:
	GOOS=windows GOARCH=amd64 go build -trimpath -ldflags="-s -w" -o build/windows/mc1ctl.exe .
	@echo "Built: build/windows/mc1ctl.exe"

install: darwin
	cp build/mc1ctl /usr/local/bin/mc1ctl
	@echo "Installed to /usr/local/bin/mc1ctl"

all: darwin linux windows
