package backup

import (
	"crypto/aes"
	"crypto/cipher"
	"crypto/rand"
	"encoding/binary"
	"encoding/hex"
	"errors"
	"fmt"
	"io"
	"os"
	"strings"
)

// File format (all big endian):
//
//	"BNBK1\n"            magic
//	8 bytes              random nonce prefix
//	repeated: uint32 len | ciphertext(len)   each chunk = AES-256-GCM of <=1MiB plaintext
//
// chunk nonce = prefix(8) + counter(4). The last chunk is sealed with
// additional data "last" so truncating the file is detected.
const (
	magic     = "BNBK1\n"
	plainSize = 1 << 20
)

func LoadKey(path string) ([]byte, error) {
	b, err := os.ReadFile(path)
	if err != nil {
		return nil, err
	}
	key, err := hex.DecodeString(strings.TrimSpace(string(b)))
	if err != nil || len(key) != 32 {
		return nil, fmt.Errorf("%s must contain a 32 byte hex key", path)
	}
	return key, nil
}

type encWriter struct {
	w       io.Writer
	gcm     cipher.AEAD
	prefix  [8]byte
	counter uint32
	buf     []byte
	closed  bool
}

func NewEncWriter(w io.Writer, key []byte) (io.WriteCloser, error) {
	block, err := aes.NewCipher(key)
	if err != nil {
		return nil, err
	}
	gcm, err := cipher.NewGCM(block)
	if err != nil {
		return nil, err
	}
	e := &encWriter{w: w, gcm: gcm, buf: make([]byte, 0, plainSize)}
	if _, err := rand.Read(e.prefix[:]); err != nil {
		return nil, err
	}
	if _, err := w.Write([]byte(magic)); err != nil {
		return nil, err
	}
	if _, err := w.Write(e.prefix[:]); err != nil {
		return nil, err
	}
	return e, nil
}

func (e *encWriter) nonce() []byte {
	n := make([]byte, 12)
	copy(n, e.prefix[:])
	binary.BigEndian.PutUint32(n[8:], e.counter)
	return n
}

func (e *encWriter) flush(last bool) error {
	var ad []byte
	if last {
		ad = []byte("last")
	}
	ct := e.gcm.Seal(nil, e.nonce(), e.buf, ad)
	e.counter++
	if e.counter == 0 {
		return errors.New("backup too large")
	}
	var l [4]byte
	binary.BigEndian.PutUint32(l[:], uint32(len(ct)))
	if _, err := e.w.Write(l[:]); err != nil {
		return err
	}
	_, err := e.w.Write(ct)
	e.buf = e.buf[:0]
	return err
}

func (e *encWriter) Write(p []byte) (int, error) {
	n := 0
	for len(p) > 0 {
		room := plainSize - len(e.buf)
		take := len(p)
		if take > room {
			take = room
		}
		e.buf = append(e.buf, p[:take]...)
		p = p[take:]
		n += take
		// keep a full chunk buffered until we know if more follows,
		// otherwise we couldn't mark the real last chunk
		if len(e.buf) == plainSize && len(p) > 0 {
			if err := e.flush(false); err != nil {
				return n, err
			}
		}
	}
	return n, nil
}

func (e *encWriter) Close() error {
	if e.closed {
		return nil
	}
	e.closed = true
	return e.flush(true)
}

type decReader struct {
	r       io.Reader
	gcm     cipher.AEAD
	prefix  [8]byte
	counter uint32
	buf     []byte
	done    bool
	next    []byte // the chunk after the current one, read ahead to know which is last
}

func NewDecReader(r io.Reader, key []byte) (io.Reader, error) {
	block, err := aes.NewCipher(key)
	if err != nil {
		return nil, err
	}
	gcm, err := cipher.NewGCM(block)
	if err != nil {
		return nil, err
	}
	head := make([]byte, len(magic)+8)
	if _, err := io.ReadFull(r, head); err != nil {
		return nil, fmt.Errorf("not a better-nginx backup: %w", err)
	}
	if string(head[:len(magic)]) != magic {
		return nil, errors.New("not a better-nginx backup (bad magic)")
	}
	d := &decReader{r: r, gcm: gcm}
	copy(d.prefix[:], head[len(magic):])
	d.next, err = d.readChunk()
	if err != nil {
		return nil, err
	}
	return d, nil
}

func (d *decReader) readChunk() ([]byte, error) {
	var l [4]byte
	if _, err := io.ReadFull(d.r, l[:]); err != nil {
		if err == io.EOF {
			return nil, nil
		}
		return nil, err
	}
	n := binary.BigEndian.Uint32(l[:])
	if n > plainSize+64 {
		return nil, errors.New("corrupt backup (chunk too large)")
	}
	ct := make([]byte, n)
	if _, err := io.ReadFull(d.r, ct); err != nil {
		return nil, fmt.Errorf("truncated backup: %w", err)
	}
	return ct, nil
}

func (d *decReader) Read(p []byte) (int, error) {
	for len(d.buf) == 0 {
		if d.done {
			return 0, io.EOF
		}
		if d.next == nil {
			return 0, errors.New("truncated backup (no final chunk)")
		}
		cur := d.next
		var err error
		d.next, err = d.readChunk()
		if err != nil {
			return 0, err
		}
		var ad []byte
		if d.next == nil {
			ad = []byte("last")
		}
		nonce := make([]byte, 12)
		copy(nonce, d.prefix[:])
		binary.BigEndian.PutUint32(nonce[8:], d.counter)
		d.counter++
		plain, err := d.gcm.Open(nil, nonce, cur, ad)
		if err != nil {
			return 0, errors.New("backup is corrupt or the key is wrong")
		}
		d.buf = plain
		if d.next == nil {
			d.done = true
		}
	}
	n := copy(p, d.buf)
	d.buf = d.buf[n:]
	return n, nil
}
