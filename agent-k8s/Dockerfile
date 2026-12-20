# Multi-stage build — small distroless runtime.
# Fully-qualified registry paths so podman with strict registries.conf can pull.
FROM docker.io/library/golang:1.23-alpine AS build
WORKDIR /src
RUN apk add --no-cache git
COPY . .
RUN go mod tidy
ARG VERSION=0.0.1
RUN CGO_ENABLED=0 GOOS=linux GOARCH=amd64 \
    go build -ldflags "-s -w -X main.Version=${VERSION}" \
    -o /out/stacksmith-k8-agent ./cmd/agent

FROM gcr.io/distroless/static-debian12:nonroot
COPY --from=build /out/stacksmith-k8-agent /usr/local/bin/stacksmith-k8-agent
USER nonroot:nonroot
ENTRYPOINT ["/usr/local/bin/stacksmith-k8-agent"]
CMD ["-c", "/etc/stacksmith-k8-agent/agent.yaml"]
