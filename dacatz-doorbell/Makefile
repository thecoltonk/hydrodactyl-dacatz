VERSION ?= $(shell git describe --tags --always --dirty 2>/dev/null || echo dev)
LDFLAGS := -s -w -X main.version=$(VERSION)
# Where the panel serves the binaries from (admin > Auto-sleep > Doorbell).
OUT ?= ../storage/app/dacatz/doorbell

.PHONY: build test vet clean

build:
	mkdir -p $(OUT)
	CGO_ENABLED=0 GOOS=linux GOARCH=amd64 go build -trimpath -ldflags '$(LDFLAGS)' -o $(OUT)/dacatz-doorbell-amd64 .
	CGO_ENABLED=0 GOOS=linux GOARCH=arm64 go build -trimpath -ldflags '$(LDFLAGS)' -o $(OUT)/dacatz-doorbell-arm64 .

test:
	go test -race ./...

vet:
	go vet ./...

clean:
	rm -f $(OUT)/dacatz-doorbell-amd64 $(OUT)/dacatz-doorbell-arm64
