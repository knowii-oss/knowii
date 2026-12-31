package film

import (
	"bytes"
	"encoding/json"
	"os"
	"reflect"
	"slices"
	"strconv"
	"strings"
	"testing"
)

type contract struct {
	Order   any `json:"order"`
	Refused []struct {
		What  string         `json:"what"`
		Set   map[string]any `json:"set"`
		Error string         `json:"error"`
	} `json:"refused"`
	Answers map[string]any `json:"answers"`
	Codes   []string       `json:"codes"`
}

func readContract(t *testing.T) (c contract) {
	t.Helper()
	b, err := os.ReadFile("testdata/contract.json")
	if err == nil {
		err = json.Unmarshal(b, &c)
	}
	if err != nil {
		t.Fatal(err)
	}
	return c
}

// put sets one value, at a path like recordings.0.end_ms.
func put(in any, path string, value any) {
	name, rest, more := strings.Cut(path, ".")
	if list, ok := in.([]any); ok {
		i, _ := strconv.Atoi(name)
		if more {
			put(list[i], rest, value)
		} else {
			list[i] = value
		}
		return
	}
	object := in.(map[string]any)
	if more {
		put(object[name], rest, value)
	} else {
		object[name] = value
	}
}

// check says what the film maker answers to an order, as the calls do it.
func check(t *testing.T, order any) string {
	t.Helper()
	b, err := json.Marshal(order)
	if err != nil {
		t.Fatal(err)
	}
	from := json.NewDecoder(bytes.NewReader(b))
	from.DisallowUnknownFields()
	var o Order
	if err := from.Decode(&o); err != nil {
		return "field"
	}
	if err := o.Check(); err != nil {
		return err.Error()
	}
	return ""
}

func TestTheOrdersOfTheContract(t *testing.T) {
	c := readContract(t)
	if got := check(t, c.Order); got != "" {
		t.Fatalf("the good order: %s", got)
	}
	for _, one := range c.Refused {
		order := readContract(t).Order
		for path, value := range one.Set {
			put(order, path, value)
		}
		if got := check(t, order); got != one.Error {
			t.Errorf("%s: %q, want %q", one.What, got, one.Error)
		}
	}
	for _, c := range []struct {
		more int
		want string
	}{{0, ""}, {1, "field"}} {
		many := readContract(t).Order
		offs := slices.Repeat([]any{[]int{1000, 2000}}, mostOffs/2)
		put(many, "recordings.0.files.0.off", offs) // two files share the limit
		put(many, "recordings.0.files.1.off", slices.Concat(offs, slices.Repeat([]any{[]int{1000, 2000}}, c.more)))
		if got := check(t, many); got != c.want {
			t.Errorf("%d times off more than there may be: %q", c.more, got)
		}
	}
}

func TestTheAnswersOfTheContract(t *testing.T) {
	c := readContract(t)
	const sum = "0123456789abcdef0123456789abcdef01234567"
	result := &Result{LengthMs: 66000, Bytes: 1234567, HasSound: true, Recordings: []Begin{{"abcdefghij0123456789", 0}, {"bbcdefghij0123456789", 61000}}}
	for what, state := range map[string]State{
		"making": {State: Making, Order: sum, DoneMs: 20000, Length: 66000},
		"done":   {State: Done, Order: sum, DoneMs: 66000, Length: 66000, Result: result},
		"failed": {State: Failed, Order: sum, Code: cause(errBroken), DoneMs: 20000, Length: 66000},
	} {
		b, _ := json.Marshal(state)
		var got any
		_ = json.Unmarshal(b, &got)
		if !reflect.DeepEqual(got, c.Answers[what]) {
			t.Errorf("%s: %s, want %v", what, b, c.Answers[what])
		}
	}
	if codes := []string{cause(errBroken), cause(errDisk), cause(errEmpty)}; !reflect.DeepEqual(codes, c.Codes) {
		t.Errorf("%v, want %v", codes, c.Codes)
	}
}

func TestTheSumOfAnOrder(t *testing.T) {
	order := func(path string, value any) (o Order) {
		all := readContract(t).Order
		put(all, path, value)
		b, _ := json.Marshal(all)
		if err := json.Unmarshal(b, &o); err != nil {
			t.Fatal(err)
		}
		return o
	}
	first := order("version", 1).sum()
	if order("min_free_bytes", 5).sum() != first {
		t.Error("the free space makes another film")
	}
	for path, value := range map[string]any{"people.0.name": "Ben", "recordings.0.files.0.to_ms": 59499, "width": 1280} {
		if order(path, value).sum() == first {
			t.Errorf("another %s is the same film", path)
		}
	}
}
