// better-nginx-agent: the privileged half of Better Nginx.
//
//	better-nginx-agent serve  [-config /etc/better-nginx/agent.json]
//	better-nginx-agent keygen -out /etc/better-nginx/agent.key [-group betternginx]
//	better-nginx-agent call   <op> ['{"json":"params"}']      (root only, for debugging)
//	better-nginx-agent backup-decrypt -key /etc/better-nginx/backup.key in.bnbk > out.tar.gz
//	better-nginx-agent version
package main

import (
	"bytes"
	"context"
	"crypto/hmac"
	"crypto/rand"
	"crypto/sha256"
	"encoding/hex"
	"encoding/json"
	"flag"
	"fmt"
	"io"
	"log"
	"net"
	"net/http"
	"os"
	"os/signal"
	"os/user"
	"strconv"
	"strings"
	"syscall"
	"time"

	"betternginx/agent/internal/app"
	"betternginx/agent/internal/audit"
	"betternginx/agent/internal/backup"
	"betternginx/agent/internal/config"
	"betternginx/agent/internal/ops"
	"betternginx/agent/internal/server"
)

const defaultConfig = "/etc/better-nginx/agent.json"

func main() {
	log.SetFlags(0)
	cmd := "serve"
	args := os.Args[1:]
	if len(args) > 0 && !strings.HasPrefix(args[0], "-") {
		cmd, args = args[0], args[1:]
	}
	var err error
	switch cmd {
	case "serve":
		err = serve(args)
	case "keygen":
		err = keygen(args)
	case "call":
		err = call(args)
	case "backup-decrypt":
		err = decrypt(args)
	case "version":
		fmt.Println(app.Version)
	default:
		err = fmt.Errorf("unknown command %q", cmd)
	}
	if err != nil {
		log.Fatalf("better-nginx-agent: %v", err)
	}
}

func readKey(path string) ([]byte, error) {
	b, err := os.ReadFile(path)
	if err != nil {
		return nil, err
	}
	// the key is used as the hex text itself, same as the php side does
	k := bytes.TrimSpace(b)
	if len(k) < 64 {
		return nil, fmt.Errorf("%s: key too short", path)
	}
	return k, nil
}

func serve(args []string) error {
	fs := flag.NewFlagSet("serve", flag.ExitOnError)
	cfgPath := fs.String("config", defaultConfig, "policy file")
	fs.Parse(args)

	cfg, err := config.Load(*cfgPath)
	if err != nil {
		return err
	}
	if os.Geteuid() != 0 && !cfg.Insecure {
		return fmt.Errorf("the agent has to run as root (or set insecure_dev_mode in a sandbox)")
	}
	key, err := readKey(cfg.KeyFile)
	if err != nil {
		return fmt.Errorf("agent key: %w (create it with `better-nginx-agent keygen`)", err)
	}
	au, err := audit.Open(cfg.AuditLog)
	if err != nil {
		return fmt.Errorf("audit log: %w", err)
	}

	ctx, stop := signal.NotifyContext(context.Background(), syscall.SIGINT, syscall.SIGTERM)
	defer stop()

	a := app.New(cfg)
	// after an update the agent exits and systemd starts the new binary
	a.Updates.Restart = stop
	a.Updates.Recover()
	initCtx, cancel := context.WithTimeout(ctx, 2*time.Minute)
	a.Init(initCtx)
	cancel()

	inst := a.Nginx.Current()
	if inst.Found {
		log.Printf("nginx %s (%s) at %s, config %s", inst.Build.Version, inst.Build.Edition, inst.Binary, inst.ConfPath)
	} else {
		log.Printf("nginx not detected (tried %s)", strings.Join(inst.Tried, ", "))
	}
	log.Printf("php-fpm installs: %d, php cli: %d, init: %s", len(a.PHP.Last().FPM), len(a.PHP.Last().CLI), a.Services.Init())

	reg := ops.NewRegistry()
	a.Register(reg)

	l, err := server.Listen(cfg.Socket, cfg.SocketGroup)
	if err != nil {
		return err
	}
	uids := a.AllowedUIDs()
	log.Printf("listening on %s (allowed uids %v, %d ops)", cfg.Socket, uids, len(reg.Names()))
	return server.New(reg, au, key, uids).Serve(ctx, l)
}

func keygen(args []string) error {
	fs := flag.NewFlagSet("keygen", flag.ExitOnError)
	out := fs.String("out", "/etc/better-nginx/agent.key", "where to write the key")
	group := fs.String("group", "", "group that may read the key (the panel user)")
	force := fs.Bool("force", false, "overwrite an existing key")
	fs.Parse(args)

	if _, err := os.Stat(*out); err == nil && !*force {
		return fmt.Errorf("%s already exists (use -force to replace it, the panel will need the new key)", *out)
	}
	b := make([]byte, 32)
	if _, err := rand.Read(b); err != nil {
		return err
	}
	mode := os.FileMode(0o600)
	if *group != "" {
		mode = 0o640
	}
	if err := os.WriteFile(*out, []byte(hex.EncodeToString(b)+"\n"), mode); err != nil {
		return err
	}
	os.Chmod(*out, mode)
	if *group != "" {
		g, err := user.LookupGroup(*group)
		if err != nil {
			return err
		}
		gid, _ := strconv.Atoi(g.Gid)
		if err := os.Chown(*out, 0, gid); err != nil {
			return err
		}
	}
	fmt.Println("wrote", *out)
	return nil
}

func call(args []string) error {
	fs := flag.NewFlagSet("call", flag.ExitOnError)
	cfgPath := fs.String("config", defaultConfig, "policy file")
	fs.Parse(args)
	if fs.NArg() < 1 {
		return fmt.Errorf("usage: call <op> [json params]")
	}
	cfg, err := config.Load(*cfgPath)
	if err != nil {
		return err
	}
	key, err := readKey(cfg.KeyFile)
	if err != nil {
		return err
	}
	params := json.RawMessage("{}")
	if fs.NArg() > 1 {
		params = json.RawMessage(fs.Arg(1))
	}
	rid := make([]byte, 12)
	rand.Read(rid)
	body, _ := json.Marshal(map[string]any{"op": fs.Arg(0), "params": params, "request_id": hex.EncodeToString(rid), "ts": time.Now().Unix()})
	ts := strconv.FormatInt(time.Now().Unix(), 10)
	mac := hmac.New(sha256.New, key)
	mac.Write([]byte(ts + "\n"))
	mac.Write(body)

	client := &http.Client{Timeout: 15 * time.Minute, Transport: &http.Transport{
		DialContext: func(ctx context.Context, _, _ string) (net.Conn, error) {
			return (&net.Dialer{}).DialContext(ctx, "unix", cfg.Socket)
		},
	}}
	req, _ := http.NewRequest(http.MethodPost, "http://agent/v1/op", bytes.NewReader(body))
	req.Header.Set("X-BN-Timestamp", ts)
	req.Header.Set("X-BN-Signature", hex.EncodeToString(mac.Sum(nil)))
	req.Header.Set("Content-Type", "application/json")
	resp, err := client.Do(req)
	if err != nil {
		return err
	}
	defer resp.Body.Close()
	var pretty bytes.Buffer
	raw, _ := io.ReadAll(resp.Body)
	if json.Indent(&pretty, raw, "", "  ") == nil {
		raw = pretty.Bytes()
	}
	os.Stdout.Write(raw)
	fmt.Println()
	if resp.StatusCode != 200 {
		os.Exit(1)
	}
	return nil
}

func decrypt(args []string) error {
	fs := flag.NewFlagSet("backup-decrypt", flag.ExitOnError)
	keyPath := fs.String("key", "/etc/better-nginx/backup.key", "backup key")
	fs.Parse(args)
	if fs.NArg() != 1 {
		return fmt.Errorf("usage: backup-decrypt -key <keyfile> <file.bnbk> > out.tar.gz")
	}
	key, err := backup.LoadKey(*keyPath)
	if err != nil {
		return err
	}
	f, err := os.Open(fs.Arg(0))
	if err != nil {
		return err
	}
	defer f.Close()
	dec, err := backup.NewDecReader(f, key)
	if err != nil {
		return err
	}
	_, err = io.Copy(os.Stdout, dec)
	return err
}
