package main

import (
	"bufio"
	"bytes"
	"encoding/binary"
	"encoding/json"
	"errors"
	"testing"
)

func TestVarIntKnownValues(t *testing.T) {
	cases := []struct {
		v    int32
		want []byte
	}{
		{0, []byte{0x00}},
		{1, []byte{0x01}},
		{127, []byte{0x7f}},
		{128, []byte{0x80, 0x01}},
		{255, []byte{0xff, 0x01}},
		{25565, []byte{0xdd, 0xc7, 0x01}},
		{2097151, []byte{0xff, 0xff, 0x7f}},
		{2147483647, []byte{0xff, 0xff, 0xff, 0xff, 0x07}},
		{-1, []byte{0xff, 0xff, 0xff, 0xff, 0x0f}},
		{-2147483648, []byte{0x80, 0x80, 0x80, 0x80, 0x08}},
	}
	for _, c := range cases {
		got := appendVarInt(nil, c.v)
		if !bytes.Equal(got, c.want) {
			t.Errorf("appendVarInt(%d) = % x, want % x", c.v, got, c.want)
		}
		back, err := readVarInt(bytes.NewReader(c.want))
		if err != nil || back != c.v {
			t.Errorf("readVarInt(% x) = %d, %v; want %d", c.want, back, err, c.v)
		}
	}
}

func TestVarIntTooLong(t *testing.T) {
	_, err := readVarInt(bytes.NewReader([]byte{0xff, 0xff, 0xff, 0xff, 0xff, 0x01}))
	if !errors.Is(err, errVarIntTooBig) {
		t.Fatalf("want errVarIntTooBig, got %v", err)
	}
}

func TestStringRoundTrip(t *testing.T) {
	for _, s := range []string{"", "Steve", "💤 Sleeping, join to wake"} {
		b := appendString(nil, s)
		got, err := readString(bytes.NewReader(b), 64)
		if err != nil || got != s {
			t.Errorf("round trip %q = %q, %v", s, got, err)
		}
	}
	// length counts bytes, not runes
	if b := appendString(nil, "💤"); b[0] != 4 {
		t.Errorf("length prefix = %d, want 4 bytes", b[0])
	}
}

func TestStringLimits(t *testing.T) {
	if _, err := readString(bytes.NewReader(appendString(nil, "toolongname_xxxxx")), 16); !errors.Is(err, errStringTooLong) {
		t.Errorf("want errStringTooLong, got %v", err)
	}
	// claims 10 bytes but only has 3
	short := append(appendVarInt(nil, 10), 'a', 'b', 'c')
	if _, err := readString(bytes.NewReader(short), 64); !errors.Is(err, errBadPacket) {
		t.Errorf("want errBadPacket, got %v", err)
	}
	neg := appendVarInt(nil, -5)
	if _, err := readString(bytes.NewReader(neg), 64); !errors.Is(err, errStringTooLong) {
		t.Errorf("negative length: want errStringTooLong, got %v", err)
	}
}

func handshakeBytes(protocol int32, host string, port uint16, next int32) []byte {
	p := appendVarInt(nil, protocol)
	p = appendString(p, host)
	p = binary.BigEndian.AppendUint16(p, port)
	p = appendVarInt(p, next)
	return framePacket(0x00, p)
}

func TestHandshakeParse(t *testing.T) {
	r := bufio.NewReader(bytes.NewReader(handshakeBytes(767, "play.example.com", 25565, 1)))
	p, err := readPacket(r)
	if err != nil {
		t.Fatal(err)
	}
	h, err := parseHandshake(p)
	if err != nil {
		t.Fatal(err)
	}
	if h.protocol != 767 || h.address != "play.example.com" || h.port != 25565 || h.nextState != 1 {
		t.Fatalf("got %+v", h)
	}
}

func TestReadPacketRejectsOversizeAndEmpty(t *testing.T) {
	big := appendVarInt(nil, maxPacketLength+1)
	if _, err := readPacket(bufio.NewReader(bytes.NewReader(big))); !errors.Is(err, errPacketTooBig) {
		t.Errorf("oversize: got %v", err)
	}
	if _, err := readPacket(bufio.NewReader(bytes.NewReader([]byte{0x00}))); !errors.Is(err, errPacketTooBig) {
		t.Errorf("empty: got %v", err)
	}
}

func TestLoginStartParse(t *testing.T) {
	// Modern Login Start: name + player UUID; the UUID is ignored.
	payload := appendString(nil, "Notch")
	payload = append(payload, make([]byte, 16)...)
	p, err := readPacket(bufio.NewReader(bytes.NewReader(framePacket(0x00, payload))))
	if err != nil {
		t.Fatal(err)
	}
	name, err := parseLoginStart(p)
	if err != nil || name != "Notch" {
		t.Fatalf("got %q, %v", name, err)
	}

	for _, bad := range []string{"", "has space", "x<script>", "abcdefghijklmnopq"} {
		p, _ := readPacket(bufio.NewReader(bytes.NewReader(framePacket(0x00, appendString(nil, bad)))))
		if _, err := parseLoginStart(p); err == nil {
			t.Errorf("name %q accepted", bad)
		}
	}
}

// decodeFrame splits a framed packet and checks the length prefix.
func decodeFrame(t *testing.T, frame []byte) (int32, *bytes.Reader) {
	t.Helper()
	r := bytes.NewReader(frame)
	length, err := readVarInt(r)
	if err != nil {
		t.Fatal(err)
	}
	if int(length) != r.Len() {
		t.Fatalf("length prefix %d, but %d bytes follow", length, r.Len())
	}
	id, err := readVarInt(r)
	if err != nil {
		t.Fatal(err)
	}
	return id, r
}

func TestStatusResponse(t *testing.T) {
	id, r := decodeFrame(t, statusPacket("💤 Sleeping, join to wake", 769))
	if id != 0x00 {
		t.Fatalf("id = %d", id)
	}
	raw, err := readString(r, 32767)
	if err != nil {
		t.Fatal(err)
	}
	var got struct {
		Version struct {
			Name     string `json:"name"`
			Protocol int    `json:"protocol"`
		} `json:"version"`
		Players struct {
			Max    int   `json:"max"`
			Online int   `json:"online"`
			Sample []any `json:"sample"`
		} `json:"players"`
		Description struct {
			Text string `json:"text"`
		} `json:"description"`
	}
	if err := json.Unmarshal([]byte(raw), &got); err != nil {
		t.Fatalf("%v: %s", err, raw)
	}
	if got.Version.Name != "Sleeping" || got.Version.Protocol != 769 {
		t.Errorf("version = %+v", got.Version)
	}
	if got.Players.Max != 0 || got.Players.Online != 0 || got.Players.Sample == nil {
		t.Errorf("players = %+v", got.Players)
	}
	if got.Description.Text != "💤 Sleeping, join to wake" {
		t.Errorf("motd = %q", got.Description.Text)
	}
}

func TestPong(t *testing.T) {
	id, r := decodeFrame(t, pongPacket(0x0102030405060708))
	if id != 0x01 || r.Len() != 8 {
		t.Fatalf("id=%d len=%d", id, r.Len())
	}
	var v int64
	_ = binary.Read(r, binary.BigEndian, &v)
	if v != 0x0102030405060708 {
		t.Errorf("payload = %x", v)
	}
}

func TestLoginDisconnectFraming(t *testing.T) {
	msg := `Waking up, rejoin in about a minute "quoted"`
	frame := loginDisconnectPacket(msg)
	id, r := decodeFrame(t, frame)
	if id != 0x00 {
		t.Fatalf("id = %d", id)
	}
	raw, err := readString(r, 32767)
	if err != nil {
		t.Fatal(err)
	}
	if r.Len() != 0 {
		t.Errorf("%d trailing bytes", r.Len())
	}
	var got struct {
		Text string `json:"text"`
	}
	if err := json.Unmarshal([]byte(raw), &got); err != nil || got.Text != msg {
		t.Fatalf("got %q (%v) from %s", got.Text, err, raw)
	}
}
