# stacksmith-k8-agent — build harness

BIN     ?= stacksmith-k8-agent
VERSION ?= 0.0.1
IMAGE   ?= registry-west.mcaster1.com/mcaster1/stacksmith-k8-agent
ARCH    ?= amd64

.PHONY: build test lint image push manifest clean

build:
	CGO_ENABLED=0 GOOS=linux GOARCH=$(ARCH) \
	go build -ldflags "-s -w -X main.Version=$(VERSION)" \
		-o bin/$(BIN) ./cmd/agent

test:
	go test ./...

lint:
	go vet ./...

image: build
	docker build -t $(IMAGE):$(VERSION) -t $(IMAGE):latest .

push:
	docker push $(IMAGE):$(VERSION)
	docker push $(IMAGE):latest

# Render the deploy manifest with a real cluster_id + bootstrap token.
# Used by the StackSmith Install Agent wizard.
manifest:
	@test -n "$(CLUSTER_ID)"  || (echo "set CLUSTER_ID="; exit 1)
	@test -n "$(BOOTSTRAP_TOKEN)" || (echo "set BOOTSTRAP_TOKEN="; exit 1)
	sed -e "s|cluster_id: 0  # REPLACE_AT_BOOTSTRAP|cluster_id: $(CLUSTER_ID)|" \
	    -e "s|bootstrap_token: \"REPLACE_AT_BOOTSTRAP\"|bootstrap_token: \"$(BOOTSTRAP_TOKEN)\"|" \
	    deploy/daemonset.yaml

clean:
	rm -rf bin/
