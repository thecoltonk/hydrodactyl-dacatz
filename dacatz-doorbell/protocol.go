package main

import (
	"bufio"
	"bytes"
	"encoding/binary"
	"encoding/json"
	"errors"
	"fmt"
	"io"
)

// Just enough of the Minecraft Java protocol to answer a server-list ping and
// read a login attempt. See https://minecraft.wiki/w/Java_Edition_protocol.

const (
	// Bigger than any handshake, status request, ping or Login Start
	// (1.19.0–1.19.2 Login Start carries a ~1.1 KB signed key).
	maxPacketLength = 4096
	maxAddressBytes = 255 * 3 // String(255), up to 3 bytes per UTF-16 unit
	maxNameBytes    = 16 * 3  // String(16)

	stateStatus   = 1
	stateLogin    = 2
	stateTransfer = 3

	legacyPingByte = 0xFE
)

var (
	errVarIntTooBig  = errors.New("varint too big")
	errPacketTooBig  = errors.New("packet too big")
	errStringTooLong = errors.New("string too long")
	errBadPacket     = errors.New("malformed packet")
)

// appendVarInt appends v in Minecraft's VarInt encoding (two's complement for negatives).
func appendVarInt(b []byte, v int32) []byte {
	u := uint32(v)
	for {
		if u&^0x7F == 0 {
			return append(b, byte(u))
		}
		b = append(b, byte(u&0x7F|0x80))
		u >>= 7
	}
}

// readVarInt reads a VarInt (at most 5 bytes).
func readVarInt(r io.ByteReader) (int32, error) {
	var result uint32
	for i := 0; i < 5; i++ {
		b, err := r.ReadByte()
		if err != nil {
			return 0, err
		}
		result |= uint32(b&0x7F) << (7 * i)
		if b&0x80 == 0 {
			return int32(result), nil
		}
	}
	return 0, errVarIntTooBig
}

func appendString(b []byte, s string) []byte {
	b = appendVarInt(b, int32(len(s)))
	return append(b, s...)
}

// readString reads a length-prefixed UTF-8 string of at most maxBytes bytes.
func readString(r *bytes.Reader, maxBytes int) (string, error) {
	n, err := readVarInt(r)
	if err != nil {
		return "", err
	}
	if n < 0 || int(n) > maxBytes {
		return "", errStringTooLong
	}
	if int(n) > r.Len() {
		return "", errBadPacket
	}
	buf := make([]byte, n)
	if _, err := io.ReadFull(r, buf); err != nil {
		return "", err
	}
	return string(buf), nil
}

// packet is one decoded frame: id plus its payload.
type packet struct {
	id   int32
	data *bytes.Reader
}

// readPacket reads one length-prefixed (uncompressed) packet.
func readPacket(r *bufio.Reader) (packet, error) {
	length, err := readVarInt(r)
	if err != nil {
		return packet{}, err
	}
	if length <= 0 || length > maxPacketLength {
		return packet{}, errPacketTooBig
	}
	body := make([]byte, length)
	if _, err := io.ReadFull(r, body); err != nil {
		return packet{}, err
	}
	br := bytes.NewReader(body)
	id, err := readVarInt(br)
	if err != nil {
		return packet{}, errBadPacket
	}
	return packet{id: id, data: br}, nil
}

// framePacket builds a length-prefixed packet.
func framePacket(id int32, payload []byte) []byte {
	body := appendVarInt(nil, id)
	body = append(body, payload...)
	out := appendVarInt(make([]byte, 0, len(body)+5), int32(len(body)))
	return append(out, body...)
}

type handshake struct {
	protocol  int32
	address   string
	port      uint16
	nextState int32
}

func parseHandshake(p packet) (handshake, error) {
	if p.id != 0x00 {
		return handshake{}, errBadPacket
	}
	var h handshake
	var err error
	if h.protocol, err = readVarInt(p.data); err != nil {
		return h, errBadPacket
	}
	if h.address, err = readString(p.data, maxAddressBytes); err != nil {
		return h, err
	}
	if err = binary.Read(p.data, binary.BigEndian, &h.port); err != nil {
		return h, errBadPacket
	}
	if h.nextState, err = readVarInt(p.data); err != nil {
		return h, errBadPacket
	}
	return h, nil
}

// parseLoginStart returns the player name from a Login Start packet.
func parseLoginStart(p packet) (string, error) {
	if p.id != 0x00 {
		return "", errBadPacket
	}
	name, err := readString(p.data, maxNameBytes)
	if err != nil {
		return "", err
	}
	if !validName(name) {
		return "", errBadPacket
	}
	return name, nil
}

func validName(name string) bool {
	if len(name) == 0 || len(name) > 16 {
		return false
	}
	for _, c := range name {
		if !(c == '_' || c >= '0' && c <= '9' || c >= 'a' && c <= 'z' || c >= 'A' && c <= 'Z') {
			return false
		}
	}
	return true
}

type statusVersion struct {
	Name     string `json:"name"`
	Protocol int32  `json:"protocol"`
}

type statusPlayers struct {
	Max    int           `json:"max"`
	Online int           `json:"online"`
	Sample []interface{} `json:"sample"`
}

type textComponent struct {
	Text string `json:"text"`
}

type statusResponse struct {
	Version     statusVersion `json:"version"`
	Players     statusPlayers `json:"players"`
	Description textComponent `json:"description"`
}

// statusPacket is the Status Response: "Sleeping", the client's own protocol
// number (so it doesn't show "outdated"), 0/0 players and the MOTD.
func statusPacket(motd string, clientProtocol int32) []byte {
	body, _ := json.Marshal(statusResponse{
		Version:     statusVersion{Name: "Sleeping", Protocol: clientProtocol},
		Players:     statusPlayers{Max: 0, Online: 0, Sample: []interface{}{}},
		Description: textComponent{Text: motd},
	})
	return framePacket(0x00, appendString(nil, string(body)))
}

// pongPacket echoes the 8-byte ping payload.
func pongPacket(payload int64) []byte {
	var b [8]byte
	binary.BigEndian.PutUint64(b[:], uint64(payload))
	return framePacket(0x01, b[:])
}

// loginDisconnectPacket is the login-state Disconnect (0x00) with a JSON text component.
func loginDisconnectPacket(message string) []byte {
	body, _ := json.Marshal(textComponent{Text: message})
	return framePacket(0x00, appendString(nil, string(body)))
}

func readPing(p packet) (int64, error) {
	if p.id != 0x01 {
		return 0, errBadPacket
	}
	var v int64
	if err := binary.Read(p.data, binary.BigEndian, &v); err != nil {
		return 0, fmt.Errorf("%w: %v", errBadPacket, err)
	}
	return v, nil
}
