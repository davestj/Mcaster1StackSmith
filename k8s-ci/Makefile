BINARY := stacksmith-k8s-ci

.PHONY: all linux darwin clean

all: linux darwin

linux:
	GOOS=linux GOARCH=amd64 go build -trimpath -ldflags="-s -w" -o build/linux/$(BINARY) .

darwin:
	go build -trimpath -ldflags="-s -w" -o build/darwin/$(BINARY) .

clean:
	rm -rf build/
